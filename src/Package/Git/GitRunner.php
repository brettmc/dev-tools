<?php

declare(strict_types=1);

namespace OpenTelemetry\DevTools\Package\Git;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Reads the state of a local git checkout.
 */
class GitRunner
{
    public function __construct(private readonly string $git = 'git')
    {
    }

    /**
     * @throws RuntimeException with git's own error, when $path is not a readable checkout
     */
    public function head(string $path): string
    {
        return trim($this->run($path, ['rev-parse', '--verify', 'HEAD']));
    }

    /**
     * Tracked files with uncommitted changes, as `git status --porcelain` lines. Untracked files,
     * such as vendor/, are not changes to what is tagged.
     *
     * @throws RuntimeException with git's own error, when $path is not a readable checkout
     * @return list<string>
     */
    public function changes(string $path): array
    {
        $status = $this->run($path, ['status', '--porcelain', '--untracked-files=no']);

        return array_values(array_filter(explode("\n", $status), static fn (string $line): bool => $line !== ''));
    }

    /**
     * Untracked files under $prefixes, as `git status --porcelain` lines. Ignored files are not
     * listed. Files outside every prefix are not either: they are not in any package.
     *
     * @param list<string> $prefixes
     * @throws RuntimeException with git's own error, when $path is not a readable checkout
     * @return list<string>
     */
    public function untracked(string $path, array $prefixes): array
    {
        if ($prefixes === []) {
            return [];
        }
        $pathspecs = array_map(static fn (string $prefix): string => trim($prefix, '/'), $prefixes);
        $status = $this->run($path, ['status', '--porcelain', '--untracked-files=all', '--', ...$pathspecs]);

        return array_values(array_filter(
            explode("\n", $status),
            static fn (string $line): bool => str_starts_with($line, '?? '),
        ));
    }

    /**
     * Whether $path is a shallow clone, whose history stops short of the first commit.
     *
     * @throws RuntimeException with git's own error, when $path is not a readable checkout
     */
    public function isShallow(string $path): bool
    {
        return trim($this->run($path, ['rev-parse', '--is-shallow-repository'])) === 'true';
    }

    /**
     * @throws RuntimeException with git's own error, when $path is not a readable checkout
     */
    public function hasCommit(string $path, string $sha): bool
    {
        return $this->test($path, ['rev-parse', '--verify', '--quiet', '--end-of-options', "{$sha}^{commit}"]);
    }

    /**
     * Whether $ancestor is $descendant or one of its ancestors.
     *
     * @throws RuntimeException with git's own error, when $path is not a readable checkout or either
     *         commit is not in it
     */
    public function isAncestor(string $path, string $ancestor, string $descendant): bool
    {
        return $this->test($path, ['merge-base', '--is-ancestor', '--end-of-options', $ancestor, $descendant]);
    }

    /**
     * The hash of the tree at $prefix in $sha, or null when $sha has nothing there. Two commits
     * with the same tree have the same content, which is how a split commit is matched to the
     * monorepo commit it was split from.
     *
     * @throws RuntimeException with git's own error, when $path is not a readable checkout or $sha
     *         is not in it
     */
    public function tree(string $path, string $sha, string $prefix): ?string
    {
        //a trailing slash would list the directory's entries, not the directory
        $entry = trim($this->run($path, ['ls-tree', '--end-of-options', $sha, '--', trim($prefix, '/')]));
        if (preg_match('/^\d+ tree ([0-9a-f]+)\t/', $entry, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * The content of $file in $sha, or null when $sha has no file there.
     *
     * @throws RuntimeException with git's own error, when $path is not a readable checkout or $sha
     *         is not in it
     */
    public function fileAt(string $path, string $sha, string $file): ?string
    {
        $entry = $this->run($path, ['ls-tree', '-z', '--end-of-options', $sha, '--', $file]);
        if (preg_match('/^\d+ blob ([0-9a-f]+)\t/', $entry, $matches) !== 1) {
            return null;
        }

        return $this->run($path, ['cat-file', 'blob', $matches[1]]);
    }

    /**
     * The commits of $sha and its history that touch $prefix, newest first. $since is a committer
     * date, as GitHub's commits API `since` is.
     *
     * The message has the trailing newline git adds stripped, so it reads the same as GitHub's.
     *
     * @throws RuntimeException with git's own error, when $path is not a readable checkout or $sha
     *         is not in it
     * @return list<array{sha: string, author: string, message: string}>
     */
    public function log(string $path, string $sha, string $prefix, ?string $since): array
    {
        $args = ['log', '--format=%H%x00%an%x00%B%x00%x1e'];
        if ($since !== null) {
            $args[] = "--since={$since}";
        }
        array_push($args, '--end-of-options', $sha, '--', trim($prefix, '/'));

        $commits = [];
        foreach (explode("\x1e", $this->run($path, $args)) as $record) {
            $record = ltrim($record, "\n");
            if ($record === '') {
                continue;
            }
            [$commitSha, $author, $message] = explode("\0", $record, 4);
            $commits[] = ['sha' => $commitSha, 'author' => $author, 'message' => rtrim($message, "\n")];
        }

        return $commits;
    }

    /**
     * The commit on HEAD's first-parent history that last added each file under $directory, in
     * the order they arrived. A file from a merged branch is added by the merge commit, so the
     * order is merge order, not commit date. A rename counts as adding the new name. A file deleted
     * since is left out, so a new one of the same name is not taken for it.
     *
     * @throws RuntimeException with git's own error, when $path is not a readable checkout
     * @return array<string, array{sha: string, subject: string}> by file path
     */
    public function addedBy(string $path, string $directory): array
    {
        $log = $this->run($path, ['log', '--first-parent', '--diff-merges=first-parent', '--format=%x1e%H%x00%s%x00', '--name-status', '-z', '--diff-filter=AD', '--no-renames', 'HEAD', '--', trim($directory, '/')]);

        /** @var array<string, array{sha: string, subject: string}|null> $newest null when deleted */
        $newest = [];
        foreach (explode("\x1e", $log) as $record) {
            if ($record === '') {
                continue;
            }
            [$sha, $subject, $files] = array_pad(explode("\0", $record, 3), 3, '');
            //each file is its status and its path, after the format's own NUL and a newline
            $fields = explode("\0", ltrim($files, "\0\n"));
            for ($i = 0; $i + 1 < count($fields); $i += 2) {
                $file = $fields[$i + 1];
                if (!array_key_exists($file, $newest)) {
                    $newest[$file] = $fields[$i] === 'A' ? ['sha' => $sha, 'subject' => $subject] : null;
                }
            }
        }

        return array_reverse(array_filter($newest, static fn (?array $commit): bool => $commit !== null), true);
    }

    /**
     * The files that differ between $revisions, as `git diff --name-only` lists them. One revision
     * compares it with the working tree, so uncommitted changes to tracked files are included.
     *
     * @param list<string> $revisions
     * @throws RuntimeException with git's own error, when $path is not a readable checkout or a
     *         revision is not in it
     * @return list<string>
     */
    public function changedFiles(string $path, array $revisions): array
    {
        //revisions come from the command line, so --end-of-options stops one being read as an option
        $diff = $this->run($path, ['diff', '--name-only', '-z', '--no-renames', '--end-of-options', ...$revisions, '--']);

        return array_values(array_filter(explode("\0", $diff), static fn (string $file): bool => $file !== ''));
    }

    /**
     * Every untracked file that is not ignored.
     *
     * @throws RuntimeException with git's own error, when $path is not a readable checkout
     * @return list<string>
     */
    public function untrackedFiles(string $path): array
    {
        $files = $this->run($path, ['ls-files', '-z', '--others', '--exclude-standard']);

        return array_values(array_filter(explode("\0", $files), static fn (string $file): bool => $file !== ''));
    }

    /**
     * @throws RuntimeException with git's own error, when $path is not a readable checkout or either
     *         ref is not in it
     */
    public function mergeBase(string $path, string $a, string $b): string
    {
        return trim($this->run($path, ['merge-base', '--end-of-options', $a, $b]));
    }

    /**
     * Commit every change to a tracked file, as $name <$email>.
     *
     * @throws RuntimeException with git's own error, when there is nothing to commit
     * @return string the sha of the new commit
     */
    public function commitAll(string $path, string $message, string $name, string $email): string
    {
        $this->run($path, ['-c', "user.name={$name}", '-c', "user.email={$email}", 'commit', '--all', '--quiet', '--file=-'], $message);

        return $this->head($path);
    }

    /**
     * Fetch $branch of $remote with its parent, which is enough to compare it with a commit built
     * on the parent.
     *
     * @throws RuntimeException with git's own error, when $remote cannot be read
     * @return string|null the sha of the branch, or null when $remote has no such branch
     */
    public function fetch(string $path, string $remote, string $branch): ?string
    {
        //ls-remote exits 2 for no such branch, which tells it apart from a remote that cannot be read
        $process = new Process([$this->git, 'ls-remote', '--exit-code', '--heads', $remote, "refs/heads/{$branch}"], $path);
        $process->run();
        if ($process->getExitCode() === 2) {
            return null;
        }
        if (!$process->isSuccessful()) {
            throw new RuntimeException(trim($process->getErrorOutput()) ?: "git ls-remote failed in {$path}");
        }
        $this->run($path, ['fetch', '--quiet', '--depth=2', $remote, "refs/heads/{$branch}"]);

        return trim($this->run($path, ['rev-parse', '--verify', 'FETCH_HEAD']));
    }

    /**
     * The message of $sha, without the trailing newlines git adds, as log() gives it.
     *
     * @throws RuntimeException with git's own error, when $path is not a readable checkout or $sha
     *         is not in it
     */
    public function message(string $path, string $sha): string
    {
        return rtrim($this->run($path, ['log', '-1', '--format=%B', '--end-of-options', $sha, '--']), "\n");
    }

    /**
     * @throws RuntimeException with git's own error, when $path is not a readable checkout
     * @return string|null the first parent of $sha, or null for a root commit
     */
    public function parent(string $path, string $sha): ?string
    {
        if (!$this->test($path, ['rev-parse', '--verify', '--quiet', '--end-of-options', "{$sha}^"])) {
            return null;
        }

        return trim($this->run($path, ['rev-parse', '--verify', '--end-of-options', "{$sha}^"]));
    }

    /**
     * Whether $a and $b have the same content.
     *
     * @throws RuntimeException with git's own error, when $path is not a readable checkout or either
     *         commit is not in it
     */
    public function sameTree(string $path, string $a, string $b): bool
    {
        return $this->test($path, ['diff', '--quiet', '--end-of-options', $a, $b, '--']);
    }

    /**
     * Push HEAD to $branch of $remote, if $branch is still at $lease. An empty $lease means the
     * branch must not exist.
     *
     * The token goes in an Authorization header set through the environment, so it is not in the
     * URL or the arguments, where git and process listings show them. It is set for $remote, as a
     * header actions/checkout persisted for the URL would win over a generic one. The empty value
     * first clears any such header, so only the token is sent.
     *
     * @throws RuntimeException with git's own error, when the push is refused
     */
    public function push(string $path, string $remote, string $branch, string $lease, ?string $token): void
    {
        $env = [];
        if ($token !== null) {
            $env = [
                'GIT_CONFIG_COUNT' => '2',
                'GIT_CONFIG_KEY_0' => "http.{$remote}.extraheader",
                'GIT_CONFIG_VALUE_0' => '',
                'GIT_CONFIG_KEY_1' => "http.{$remote}.extraheader",
                'GIT_CONFIG_VALUE_1' => 'Authorization: Basic ' . base64_encode("x-access-token:{$token}"),
            ];
        }

        try {
            $this->run($path, ['push', '--quiet', "--force-with-lease=refs/heads/{$branch}:{$lease}", $remote, "HEAD:refs/heads/{$branch}"], env: $env);
        } catch (RuntimeException $e) {
            if ($token === null || $token === '') {
                throw $e;
            }

            throw new RuntimeException(str_replace($token, '***', $e->getMessage()));
        }
    }

    /**
     * Run a git command that answers yes or no by exiting 0 or 1. Any other exit is an error.
     *
     * @param list<string> $args
     */
    private function test(string $path, array $args): bool
    {
        $process = new Process([$this->git, ...$args], $path);
        $process->run();
        $code = $process->getExitCode();
        if ($code !== 0 && $code !== 1) {
            throw new RuntimeException(trim($process->getErrorOutput()) ?: "git {$args[0]} failed in {$path}");
        }

        return $code === 0;
    }

    /**
     * @param list<string> $args
     * @param array<string, string> $env
     */
    private function run(string $path, array $args, ?string $input = null, array $env = []): string
    {
        $process = new Process([$this->git, ...$args], $path, $env ?: null, $input);
        $process->run();
        if (!$process->isSuccessful()) {
            throw new RuntimeException(trim($process->getErrorOutput()) ?: "git {$args[0]} failed in {$path}");
        }

        return $process->getOutput();
    }
}
