<?php

declare(strict_types=1);

namespace OpenTelemetry\DevTools\Tests\Unit\Console\Command\Release;

use Nyholm\Psr7\Response;
use OpenTelemetry\DevTools\Console\Command\Release\ReleasePrepCommand;
use OpenTelemetry\DevTools\Console\Release\GitHub;
use OpenTelemetry\DevTools\Package\Git\GitRunner;
use OpenTelemetry\DevTools\Package\Spi\PackageDependencyReader;
use OpenTelemetry\DevTools\Package\Spi\ProviderDependencies;
use OpenTelemetry\DevTools\Package\Spi\ProviderDependency;
use OpenTelemetry\DevTools\Tests\Unit\Behavior\UsesVfsTrait;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @covers \OpenTelemetry\DevTools\Console\Command\Release\ReleasePrepCommand
 */
class ReleasePrepCommandTest extends TestCase
{
    use UsesVfsTrait;

    private const DATE = '2026-11-03';
    private const FIXED = "# Changelog\n\n## Unreleased\n\n### Fixed\n\n- A bug.\n\n## 1.0.0 and earlier\n\nSee releases.\n";
    private const ADDED = "# Changelog\n\n## Unreleased\n\n### Added\n\n- A feature.\n\n## 1.0.0 and earlier\n\nSee releases.\n";
    private const BREAKING = "# Changelog\n\n## Unreleased\n\n### Breaking changes\n\n- Dropped X.\n\n## 1.0.0 and earlier\n\nSee releases.\n";
    private const EMPTY = "# Changelog\n\n## Unreleased\n\n## 1.0.0 and earlier\n\nSee releases.\n";

    /** @var array<string, string> latest tag by downstream project, eg api => 1.10.1 */
    private array $releases = [];
    private ProviderDependencies $dependencies;
    private RuntimeException|\Error|null $readError = null;
    private CommandTester $tester;
    /** @var list<string> URLs requested */
    private array $requests = [];
    /** tip of the upstream branch on GitHub, null for a failed lookup */
    private ?string $tip = 'abc123';
    /** HEAD of the checkout */
    private string $head = 'abc123';
    /** status of the latest release lookups */
    private int $latestStatus = 200;
    private bool $tipIsLocal = true;
    private bool $tipIsAncestor = true;
    private ?RuntimeException $gitError = null;
    /** @var list<string> uncommitted changes, as `git status --porcelain` lines */
    private array $changes = [];
    /** @var list<array{0: string, 1: string, 2: string}> arguments of each isAncestor() call */
    private array $ancestorChecks = [];
    /** @var array<string, array{sha: string, subject: string}> the commit that added each file, oldest first */
    private array $added = [];
    /** @var array<string, list<int>> the merged pull requests of each commit, which GitHub does not have when missing */
    private array $pulls = [];
    private bool $shallow = false;
    private bool $historyRead = false;

    #[\Override]
    public function setUp(): void
    {
        $this->setUpVcs();
        $this->releases = ['api' => '1.10.1', 'sdk' => '1.15.0'];
        $this->dependencies = new ProviderDependencies();
    }

    public function test_dry_run_reports_the_suggestion_and_writes_nothing(): void
    {
        $this->monorepo(['src/API' => ['api', self::ADDED]]);

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true]));
        $display = $this->tester->getDisplay();
        $this->assertStringContainsString('opentelemetry-php/api', $display);
        $this->assertStringContainsString('1.10.1', $display);
        $this->assertStringContainsString('1.11.0', $display);
        $this->assertStringContainsString('[DRY-RUN]', $display);
        $this->assertSame(self::ADDED, $this->changelog('src/API'));
    }

    public function test_no_interaction_accepts_the_suggestion_and_prepares_the_changelog(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);

        $this->assertSame(Command::SUCCESS, $this->prep([], ['interactive' => false]));
        $this->assertSame(
            "# Changelog\n\n## Unreleased\n\n## 1.10.2 - 2026-11-03\n\n### Fixed\n\n- A bug.\n\n## 1.0.0 and earlier\n\nSee releases.\n",
            $this->changelog('src/API')
        );
        $this->assertStringContainsString('src/API/CHANGELOG.md', $this->tester->getDisplay());
        $this->assertStringContainsString('release:run', $this->tester->getDisplay());
    }

    public function test_no_github_token_is_needed(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);

        $this->assertSame(Command::SUCCESS, $this->prep([], ['interactive' => false]));
    }

    public function test_blank_answer_accepts_the_suggestion(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);

        $this->assertSame(Command::SUCCESS, $this->prep([], ['inputs' => ['']]));
        $this->assertStringContainsString('## 1.10.2 - 2026-11-03', $this->changelog('src/API'));
    }

    public function test_skip_answer_leaves_the_changelog_alone(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);

        $this->assertSame(Command::SUCCESS, $this->prep([], ['inputs' => ['skip']]));
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
    }

    public function test_typed_version_overrides_the_suggestion(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);

        $this->assertSame(Command::SUCCESS, $this->prep([], ['inputs' => ['2.0.0']]));
        $this->assertStringContainsString('## 2.0.0 - 2026-11-03', $this->changelog('src/API'));
    }

    public function test_set_overrides_without_prompting(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED], 'src/SDK' => ['sdk', self::FIXED]]);

        $this->assertSame(Command::SUCCESS, $this->prep(['--set' => ['sdk=1.20.0']], ['interactive' => false]));
        $this->assertStringContainsString('## 1.20.0 - 2026-11-03', $this->changelog('src/SDK'));
        $this->assertStringContainsString('## 1.10.2 - 2026-11-03', $this->changelog('src/API'));
    }

    public function test_set_accepts_the_composer_package_name(): void
    {
        $this->monorepo(['src/SDK' => ['sdk', self::FIXED]]);

        $this->assertSame(Command::SUCCESS, $this->prep(['--set' => ['open-telemetry/sdk=1.20.0']], ['interactive' => false]));
        $this->assertStringContainsString('## 1.20.0 - 2026-11-03', $this->changelog('src/SDK'));
    }

    public function test_set_accepts_the_composer_name_from_the_package(): void
    {
        $this->monorepo(['src/Instrumentation/Laravel' => ['opentelemetry-auto-laravel', self::FIXED]]);
        file_put_contents(
            $this->root->url() . '/src/Instrumentation/Laravel/composer.json',
            '{"name":"open-telemetry/opentelemetry-auto-laravel"}'
        );
        $this->releases = ['opentelemetry-auto-laravel' => '1.0.0'];

        $this->assertSame(Command::SUCCESS, $this->prep(['--set' => ['open-telemetry/opentelemetry-auto-laravel=1.2.0']], ['interactive' => false]));
        $this->assertStringContainsString('## 1.2.0 - 2026-11-03', $this->changelog('src/Instrumentation/Laravel'));
    }

    public function test_composer_name_comes_from_composer_json_not_the_repository_name(): void
    {
        $this->monorepo(['src/Instrumentation/Laravel' => ['contrib-laravel', self::FIXED]]);
        file_put_contents(
            $this->root->url() . '/src/Instrumentation/Laravel/composer.json',
            '{"name":"open-telemetry/opentelemetry-auto-laravel"}'
        );
        $this->releases = ['contrib-laravel' => '1.0.0'];

        $this->assertSame(Command::FAILURE, $this->prep(['--set' => ['open-telemetry/contrib-laravel=1.2.0']], ['interactive' => false]));
        $this->assertStringContainsString('open-telemetry/contrib-laravel', $this->tester->getDisplay());
    }

    public function test_set_with_a_bad_version_fails_before_writing(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);

        $this->assertSame(Command::FAILURE, $this->prep(['--set' => ['api=banana']], ['interactive' => false]));
        $this->assertStringContainsString('banana', $this->tester->getDisplay());
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
    }

    public function test_set_skip_leaves_the_changelog_and_alias_alone_and_reports_it(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED], 'src/SDK' => ['sdk', self::FIXED]]);
        $this->alias('src/SDK', 'open-telemetry/sdk', '1.15.x-dev');

        $this->assertSame(Command::SUCCESS, $this->prep(['--set' => ['sdk=skip']], ['interactive' => false]));
        $this->assertSame('1.15.x-dev', $this->branchAlias('src/SDK'));
        $this->assertStringNotContainsString('## 1.15.1', $this->changelog('src/SDK'));
        $this->assertStringContainsString('## 1.10.2 - 2026-11-03', $this->changelog('src/API'));
        $this->assertMatchesRegularExpression('/sdk\s*\|\s*1\.15\.0\s*\|\s*\|\s*skipped by --set/', $this->tester->getDisplay());
    }

    public function test_set_skip_is_not_asked_about(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);

        $this->assertSame(Command::SUCCESS, $this->prep(['--set' => ['api=skip']], ['inputs' => []]));
        $this->assertStringNotContainsString('Version to release', $this->tester->getDisplay());
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
    }

    public function test_set_for_an_unknown_package_fails(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);

        $this->assertSame(Command::FAILURE, $this->prep(['--set' => ['nope=1.0.0']], ['interactive' => false]));
        $this->assertStringContainsString('nope', $this->tester->getDisplay());
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
    }

    public function test_package_without_a_changelog_is_skipped_and_reported(): void
    {
        $this->monorepo(['src/API' => ['api', null]]);

        $this->assertSame(Command::SUCCESS, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString('no CHANGELOG.md', $this->tester->getDisplay());
    }

    public function test_relative_path_reports_a_package_without_a_changelog(): void
    {
        $this->monorepo(['src/API' => ['api', null]]);
        $base = sys_get_temp_dir() . '/release-prep-' . bin2hex(random_bytes(4));
        mkdir("{$base}/monorepo/src/API", 0o777, true);
        copy($this->root->url() . '/.gitsplit.yml', "{$base}/monorepo/.gitsplit.yml");
        $cwd = (string) getcwd();
        chdir($base);

        try {
            $status = $this->prep(['--path' => 'monorepo'], ['interactive' => false]);
        } finally {
            chdir($cwd);
            exec('rm -rf ' . escapeshellarg($base));
        }

        $this->assertStringNotContainsString('resolves outside', $this->tester->getDisplay());
        $this->assertStringContainsString('no CHANGELOG.md', $this->tester->getDisplay());
        $this->assertSame(Command::SUCCESS, $status);
    }

    public function test_package_with_nothing_unreleased_is_not_released(): void
    {
        $this->monorepo(['src/API' => ['api', self::EMPTY]]);

        $this->assertSame(Command::SUCCESS, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString('no unreleased changes', $this->tester->getDisplay());
        $this->assertSame(self::EMPTY, $this->changelog('src/API'));
    }

    public function test_unknown_heading_fails_and_names_the_heading(): void
    {
        $bad = "# Changelog\n\n## Unreleased\n\n### Housekeeping\n\n- Tidied.\n";
        $this->monorepo(['src/API' => ['api', $bad]]);

        $this->assertSame(Command::FAILURE, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString('Housekeeping', $this->tester->getDisplay());
        $this->assertSame($bad, $this->changelog('src/API'));
    }

    public function test_a_fragment_raises_the_suggestion_and_a_dry_run_leaves_it(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);
        $this->fragment('src/API', 'feature.md', "### Added\n\n- A feature.\n");

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true]));
        $this->assertStringContainsString('1.11.0', $this->tester->getDisplay());
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
        $this->assertTrue($this->hasFragment('src/API', 'feature.md'));
    }

    public function test_a_dry_run_reads_no_history_so_a_shallow_clone_will_do(): void
    {
        $this->monorepo(['src/API' => ['api', self::EMPTY]]);
        $this->fragment('src/API', 'fix.md', "### Fixed\n\n- A fix.\n");
        $this->added = ['src/API/.changelog/fix.md' => ['sha' => 'sha1', 'subject' => 'Fix']];
        $this->shallow = true;

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true]));
        $this->assertStringContainsString('1.10.2', $this->tester->getDisplay());
        $this->assertFalse($this->historyRead);
        $this->assertSame([], preg_grep('#/pulls$#', $this->requests));
    }

    public function test_json_format_changes_include_the_fragments(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);
        $this->fragment('src/API', 'b.md', "### Fixed\n\n- Fix B.\n");
        $this->fragment('src/API', 'a.md', "### Fixed\n\n- Fix A.\n\n### Added\n\n- A feature.\n");

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true, '--format' => 'json'], ['capture_stderr_separately' => true]));

        $json = json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['Added' => ['A feature.'], 'Fixed' => ['A bug.', 'Fix A.', 'Fix B.']], $json['packages'][0]['changes']);
    }

    public function test_only_markdown_files_are_fragments(): void
    {
        $this->monorepo(['src/API' => ['api', self::EMPTY]]);
        $this->fragment('src/API', 'notes.txt', 'Not a fragment.');

        $this->assertSame(Command::SUCCESS, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString('no unreleased changes', $this->tester->getDisplay());
        $this->assertTrue($this->hasFragment('src/API', 'notes.txt'));
    }

    public function test_other_files_among_the_fragments_are_warned_about(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);
        $this->fragment('src/API', 'fix.MD', "### Fixed\n\n- A fix.\n");
        $this->fragment('src/API', 'sub/fix.md', "### Fixed\n\n- A fix.\n");
        $this->fragment('src/API', '.gitkeep', '');

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true]));
        $display = $this->tester->getDisplay();
        $this->assertStringContainsString('- src/API/.changelog/fix.MD is not a fragment, as only *.md files are read', $display);
        $this->assertStringContainsString('- src/API/.changelog/sub is not a fragment, as only *.md files are read', $display);
        $this->assertStringNotContainsString('.gitkeep', $display);
        $this->assertStringContainsString('1.10.2', $display);
    }

    public function test_a_fragment_that_does_not_parse_fails_naming_its_file_and_line(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);
        $this->fragment('src/API', 'bad.md', "### Housekeeping\n\n- Tidied.\n");

        $this->assertSame(Command::FAILURE, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString('src/API/.changelog/bad.md: line 1: Unknown section "Housekeeping"', $this->tester->getDisplay());
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
        $this->assertTrue($this->hasFragment('src/API', 'bad.md'));
    }

    public function test_a_fragment_directory_that_cannot_be_read_fails(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);
        $this->fragment('src/API', 'feature.md', "### Added\n\n- A feature.\n");
        chmod($this->root->url() . '/src/API/.changelog', 0o000);

        $this->assertSame(Command::FAILURE, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString('could not read src/API/.changelog', $this->tester->getDisplay());
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
    }

    public function test_fragments_in_a_package_without_a_changelog_fail(): void
    {
        $this->monorepo(['src/API' => ['api', null]]);
        $this->fragment('src/API', 'fix.md', "### Fixed\n\n- A fix.\n");

        $this->assertSame(Command::FAILURE, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString('src/API/.changelog has fragments but no CHANGELOG.md to release them in', $this->tester->getDisplay());
    }

    public function test_a_package_with_only_fragments_is_released_and_they_are_deleted(): void
    {
        $this->monorepo(['src/API' => ['api', self::EMPTY]]);
        $this->fragment('src/API', 'fix.md', "### Fixed\n\n- A fix.\n");

        $this->assertSame(Command::SUCCESS, $this->prep([], ['interactive' => false]));
        $this->assertSame(
            "# Changelog\n\n## Unreleased\n\n## 1.10.2 - 2026-11-03\n\n### Fixed\n\n- A fix.\n\n## 1.0.0 and earlier\n\nSee releases.\n",
            $this->changelog('src/API')
        );
        $this->assertFalse($this->hasFragment('src/API', 'fix.md'));
        $this->assertMatchesRegularExpression('#Changed \d+ files:\n(  .*\n)*  src/API/\.changelog/fix\.md\n#', $this->tester->getDisplay());
    }

    public function test_fragments_are_written_in_merge_order_with_their_pull_requests(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);
        foreach (['a', 'b', 'c', 'd'] as $name) {
            $this->fragment('src/API', "{$name}.md", "### Fixed\n\n- Fix " . strtoupper($name) . ".\n");
        }
        $this->added = [
            'src/API/.changelog/b.md' => ['sha' => 'sha-b', 'subject' => 'Fix B'],
            'src/SDK/.changelog/x.md' => ['sha' => 'sha-x', 'subject' => 'Fix X (#99)'],
            'src/API/.changelog/a.md' => ['sha' => 'sha-a', 'subject' => 'Fix A (#10)'],
            'src/API/.changelog/gone.md' => ['sha' => 'sha-gone', 'subject' => 'Released already (#5)'],
            'src/API/.changelog/d.md' => ['sha' => 'sha-d', 'subject' => 'Fix D'],
        ];
        $this->pulls = ['sha-b' => [11], 'sha-a' => [10], 'sha-d' => []];

        $this->assertSame(Command::SUCCESS, $this->prep([], ['interactive' => false]));

        $url = 'https://github.com/open-telemetry/opentelemetry-php/pull/';
        $this->assertSame(
            "# Changelog\n\n## Unreleased\n\n## 1.10.2 - 2026-11-03\n\n### Fixed\n\n- A bug.\n- Fix B ([#11]).\n- Fix A ([#10]).\n- Fix D.\n- Fix C.\n\n## 1.0.0 and earlier\n\nSee releases.\n\n[#10]: {$url}10\n[#11]: {$url}11\n",
            $this->changelog('src/API')
        );
        $this->assertSame(
            [
                'https://api.github.com/repos/open-telemetry/opentelemetry-php/commits/sha-b/pulls',
                'https://api.github.com/repos/open-telemetry/opentelemetry-php/commits/sha-a/pulls',
                'https://api.github.com/repos/open-telemetry/opentelemetry-php/commits/sha-d/pulls',
            ],
            array_values(preg_grep('#/pulls$#', $this->requests)),
        );
        $display = $this->tester->getDisplay();
        $this->assertStringContainsString(
            "Changelog fragments:\n  src/API/.changelog/b.md: #11\n  src/API/.changelog/a.md: #10\n  src/API/.changelog/d.md: no pull request found, so no link\n  src/API/.changelog/c.md: not committed, so no link\n",
            $display,
        );
        foreach (['a', 'b', 'c', 'd'] as $name) {
            $this->assertFalse($this->hasFragment('src/API', "{$name}.md"));
            $this->assertStringContainsString("  src/API/.changelog/{$name}.md\n", $display);
        }
    }

    public function test_a_subject_number_is_used_only_when_github_agrees(): void
    {
        $this->monorepo(['src/API' => ['api', self::EMPTY]]);
        $this->fragment('src/API', 'a.md', "### Fixed\n\n- Fix A.\n");
        $this->fragment('src/API', 'b.md', "### Fixed\n\n- Fix B.\n");
        $this->added = [
            'src/API/.changelog/a.md' => ['sha' => 'sha-a', 'subject' => 'Fix A (#1234)'],
            'src/API/.changelog/b.md' => ['sha' => 'sha-b', 'subject' => 'Fix B (#21)'],
        ];
        $this->pulls = ['sha-a' => [1300], 'sha-b' => [20, 21]];

        $this->assertSame(Command::SUCCESS, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString("- Fix A ([#1300]).\n- Fix B ([#21]).\n", $this->changelog('src/API'));
    }

    public function test_a_failed_pull_request_lookup_fails_and_writes_nothing(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);
        $this->fragment('src/API', 'fix.md', "### Fixed\n\n- A fix.\n");
        $this->added = ['src/API/.changelog/fix.md' => ['sha' => 'sha-unknown', 'subject' => 'Fix']];

        $this->assertSame(Command::FAILURE, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString('No commit found for SHA: sha-unknown', $this->tester->getDisplay());
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
        $this->assertTrue($this->hasFragment('src/API', 'fix.md'));
    }

    public function test_a_shallow_clone_with_fragments_fails_and_writes_nothing(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);
        $this->fragment('src/API', 'fix.md', "### Fixed\n\n- A fix.\n");
        $this->shallow = true;

        $this->assertSame(Command::FAILURE, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString('shallow clone', $this->tester->getDisplay());
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
        $this->assertTrue($this->hasFragment('src/API', 'fix.md'));
    }

    public function test_fragment_pull_requests_are_found_before_any_package_is_written(): void
    {
        $this->monorepo(['src/API' => ['api', self::ADDED], 'src/SDK' => ['sdk', self::FIXED]]);
        $this->alias('src/API', 'open-telemetry/api', '1.10.x-dev');
        $this->fragment('src/SDK', 'fix.md', "### Fixed\n\n- A fix.\n");
        $this->shallow = true;

        $this->assertSame(Command::FAILURE, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString('shallow clone', $this->tester->getDisplay());
        $this->assertSame(self::ADDED, $this->changelog('src/API'));
        $this->assertSame('1.10.x-dev', $this->branchAlias('src/API'));
        $this->assertSame(self::FIXED, $this->changelog('src/SDK'));
    }

    public function test_a_fragment_that_cannot_be_deleted_fails_and_leaves_its_package_as_it_was(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);
        $this->alias('src/API', 'open-telemetry/api', '1.10.x-dev');
        $this->fragment('src/API', 'fix.md', "### Fixed\n\n- A fix.\n");
        chmod($this->root->url() . '/src/API/.changelog', 0o555);

        $this->assertSame(Command::FAILURE, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString('could not delete src/API/.changelog/fix.md', $this->tester->getDisplay());
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
        $this->assertSame('1.10.x-dev', $this->branchAlias('src/API'));
        $this->assertTrue($this->hasFragment('src/API', 'fix.md'));
    }

    public function test_a_changelog_that_cannot_be_written_keeps_its_fragments(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);
        $this->fragment('src/API', 'fix.md', "### Fixed\n\n- A fix.\n");
        chmod($this->root->url() . '/src/API/CHANGELOG.md', 0o444);

        $this->assertSame(Command::FAILURE, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString('could not write', $this->tester->getDisplay());
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
        $this->assertTrue($this->hasFragment('src/API', 'fix.md'));
    }

    public function test_a_shallow_clone_without_fragments_is_prepared(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);
        $this->shallow = true;

        $this->assertSame(Command::SUCCESS, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString('## 1.10.2 - 2026-11-03', $this->changelog('src/API'));
    }

    public function test_a_package_skipped_at_the_prompt_keeps_its_fragments(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);
        $this->fragment('src/API', 'fix.md', "### Fixed\n\n- A fix.\n");

        $this->assertSame(Command::SUCCESS, $this->prep([], ['inputs' => ['skip']]));
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
        $this->assertTrue($this->hasFragment('src/API', 'fix.md'));
        $this->assertFalse($this->historyRead);
    }

    public function test_json_format_markdown_lists_the_fragments(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);
        $this->fragment('src/API', 'fix.md', "### Fixed\n\n- A fix.\n");
        $this->added = ['src/API/.changelog/fix.md' => ['sha' => 'sha1', 'subject' => 'Fix (#12)']];
        $this->pulls = ['sha1' => [12]];

        $this->assertSame(Command::SUCCESS, $this->prep(['--format' => 'json'], ['interactive' => false, 'capture_stderr_separately' => true]));

        $this->assertStringContainsString("Changelog fragments:\n  src/API/.changelog/fix.md: #12\n", json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['markdown']);
    }

    public function test_breaking_entries_are_listed_and_still_a_minor(): void
    {
        $this->monorepo(['src/API' => ['api', self::BREAKING]]);

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true]));
        $display = $this->tester->getDisplay();
        $this->assertStringContainsString('1.11.0', $display);
        $this->assertStringContainsString('Dropped X.', $display);
    }

    public function test_forced_major_without_breaking_entries_warns(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);

        $this->assertSame(Command::SUCCESS, $this->prep(['--set' => ['api=2.0.0']], ['interactive' => false]));
        $this->assertStringContainsString('major', $this->tester->getDisplay());
        $this->assertStringContainsString('## 2.0.0 - 2026-11-03', $this->changelog('src/API'));
    }

    public function test_forced_major_with_breaking_entries_does_not_warn_about_missing_entries(): void
    {
        $this->monorepo(['src/API' => ['api', self::BREAKING]]);

        $this->assertSame(Command::SUCCESS, $this->prep(['--set' => ['api=2.0.0']], ['interactive' => false]));
        $this->assertStringNotContainsString('no breaking', $this->tester->getDisplay());
    }

    public function test_pre_release_latest_has_no_default_when_not_interactive(): void
    {
        $this->releases = ['api' => '1.0.0RC1'];
        $this->monorepo(['src/API' => ['api', self::ADDED]]);

        $this->assertSame(Command::SUCCESS, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString('pre-release', $this->tester->getDisplay());
        $this->assertSame(self::ADDED, $this->changelog('src/API'));
    }

    public function test_pre_release_latest_prompts_without_a_default(): void
    {
        $this->releases = ['api' => '1.0.0RC1'];
        $this->monorepo(['src/API' => ['api', self::ADDED]]);

        $this->assertSame(Command::SUCCESS, $this->prep([], ['inputs' => ['1.0.0']]));
        $this->assertStringContainsString('## 1.0.0 - 2026-11-03', $this->changelog('src/API'));
    }

    public function test_undecided_packages_are_listed_after_the_table(): void
    {
        $this->releases = ['api' => '1.0.0RC1', 'sdk' => '1.15.0'];
        $this->monorepo(['src/API' => ['api', self::ADDED], 'src/SDK' => ['sdk', self::FIXED]]);

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true]));
        $this->assertStringContainsString(
            "\nNo version suggested, choose one with --set=<package>=<version>:\n- opentelemetry-php/api\n",
            $this->tester->getDisplay()
        );
        $this->assertStringNotContainsString('- opentelemetry-php/sdk', $this->tester->getDisplay());
    }

    public function test_undecided_packages_are_listed_in_markdown(): void
    {
        $this->releases = ['api' => '1.0.0RC1'];
        $this->monorepo(['src/API' => ['api', self::ADDED]]);

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true, '--format' => 'markdown']));
        $this->assertStringContainsString(
            "\n**No version suggested**, choose one with `--set=<package>=<version>`:\n- opentelemetry-php/api\n",
            $this->tester->getDisplay()
        );
    }

    public function test_no_undecided_list_when_every_package_has_a_suggestion(): void
    {
        $this->monorepo(['src/API' => ['api', self::ADDED]]);

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true]));
        $this->assertStringNotContainsString('No version suggested', $this->tester->getDisplay());
    }

    public function test_json_format_marks_a_package_undecided(): void
    {
        $this->releases = ['api' => '1.0.0RC1', 'sdk' => '1.15.0'];
        $this->monorepo(['src/API' => ['api', self::ADDED], 'src/SDK' => ['sdk', self::FIXED]]);

        $this->assertSame(Command::SUCCESS, $this->prep(['--format' => 'json'], ['interactive' => false, 'capture_stderr_separately' => true]));

        $json = json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([true, false], array_column($json['packages'], 'undecided'));
        $this->assertSame([null, '1.15.1'], array_column($json['packages'], 'version'));
    }

    public function test_json_format_package_chosen_at_the_prompt_is_not_undecided(): void
    {
        $this->releases = ['api' => '1.0.0RC1'];
        $this->monorepo(['src/API' => ['api', self::ADDED]]);

        $this->assertSame(Command::SUCCESS, $this->prep(['--format' => 'json'], ['inputs' => ['1.0.0'], 'capture_stderr_separately' => true]));

        $json = json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([false], array_column($json['packages'], 'undecided'));
        $this->assertSame(['1.0.0'], array_column($json['packages'], 'version'));
    }

    public function test_package_with_no_release_is_skipped(): void
    {
        $this->releases = [];
        $this->monorepo(['src/API' => ['api', self::ADDED]]);

        $this->assertSame(Command::SUCCESS, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString('no release', $this->tester->getDisplay());
        $this->assertSame(self::ADDED, $this->changelog('src/API'));
    }

    public function test_split_prefix_outside_the_checkout_is_refused(): void
    {
        $this->monorepo(['../outside' => ['api', self::FIXED]]);

        $this->assertSame(Command::FAILURE, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString('resolves outside', $this->tester->getDisplay());
    }

    public function test_filter_limits_the_packages(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED], 'src/SDK' => ['sdk', self::FIXED]]);

        $this->assertSame(Command::SUCCESS, $this->prep(['--filter' => 'SDK'], ['interactive' => false]));
        $this->assertStringContainsString('## 1.15.1', $this->changelog('src/SDK'));
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
    }

    public function test_bad_date_fails(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);

        $this->assertSame(Command::FAILURE, $this->prep(['--date' => '3 November'], ['interactive' => false]));
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
    }

    public function test_path_that_is_not_a_monorepo_fails(): void
    {
        $this->assertSame(Command::FAILURE, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString('is not a monorepo checkout', $this->tester->getDisplay());
    }

    public function test_split_without_a_target_fails_naming_it(): void
    {
        $this->monorepo([]);
        file_put_contents($this->root->url() . '/.gitsplit.yml', "splits:\n  - prefix: \"src/API\"\n");

        $this->assertSame(Command::FAILURE, $this->prep([], ['interactive' => false]));
        $this->assertSame([], $this->requests);
        $this->assertStringContainsString('.gitsplit.yml split 1 has no target', $this->tester->getDisplay());
    }

    public function test_path_that_does_not_exist_fails_naming_it(): void
    {
        $this->assertSame(Command::FAILURE, $this->prep(['--path' => '/nowhere/monorepo'], ['interactive' => false]));
        $this->assertStringContainsString('--path /nowhere/monorepo is not a directory', $this->tester->getDisplay());
    }

    public function test_markdown_format_prints_a_table_for_a_pull_request_body(): void
    {
        $this->monorepo(['src/API' => ['api', self::BREAKING]]);

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true, '--format' => 'markdown']));
        $display = $this->tester->getDisplay();
        $this->assertStringContainsString('| Package               | Latest | Suggested | Reason                    |', $display);
        $this->assertStringContainsString('| opentelemetry-php/api | 1.10.1 | 1.11.0    | breaking changes recorded |', $display);
        $this->assertStringContainsString('- Dropped X.', $display);
    }

    public function test_markdown_format_resolves_references_in_warnings(): void
    {
        $this->monorepo(['src/API' => ['api', str_replace('- Dropped X.', '- Dropped X ([#7], [GHSA-1]).', self::BREAKING)
            . "\n[#7]: https://github.com/open-telemetry/opentelemetry-php/pull/7\n[GHSA-1]: https://github.com/advisories/GHSA-1\n"]]);

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true, '--format' => 'markdown']));

        $this->assertStringContainsString('- Dropped X (#7, [GHSA-1](https://github.com/advisories/GHSA-1)).', $this->tester->getDisplay());
    }

    public function test_text_format_leaves_references_as_written(): void
    {
        $this->monorepo(['src/API' => ['api', str_replace('- Dropped X.', '- Dropped X ([#7]).', self::BREAKING)
            . "\n[#7]: https://github.com/open-telemetry/opentelemetry-php/pull/7\n"]]);

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true]));

        $this->assertStringContainsString('- Dropped X ([#7]).', $this->tester->getDisplay());
    }

    public function test_json_format_prints_the_packages_and_order_on_stdout(): void
    {
        $this->monorepo(['src/API' => ['api', self::ADDED], 'src/SDK' => ['sdk', self::BREAKING], 'src/Context' => ['context', self::EMPTY]]);
        $this->composer('src/API', 'open-telemetry/api', []);
        $this->composer('src/SDK', 'open-telemetry/sdk', ['open-telemetry/api' => '^1.11']);
        $this->releases['context'] = '1.4.0';

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true, '--format' => 'json'], ['capture_stderr_separately' => true]));

        $json = json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertStringStartsWith('| Package ', $json['markdown']);
        unset($json['markdown']);
        $this->assertSame([
            'packages' => [
                ['package' => 'open-telemetry/api', 'repository' => 'opentelemetry-php/api', 'latest' => '1.10.1', 'version' => '1.11.0', 'reason' => 'new features', 'warnings' => [], 'undecided' => false, 'changes' => ['Added' => ['A feature.']]],
                ['package' => 'open-telemetry/sdk', 'repository' => 'opentelemetry-php/sdk', 'latest' => '1.15.0', 'version' => '1.16.0', 'reason' => 'breaking changes recorded', 'warnings' => ['Dropped X.'], 'undecided' => false, 'changes' => ['Breaking changes' => ['Dropped X.']]],
                ['package' => 'open-telemetry/context', 'repository' => 'opentelemetry-php/context', 'latest' => '1.4.0', 'version' => null, 'reason' => 'no unreleased changes', 'warnings' => [], 'undecided' => false, 'changes' => []],
            ],
            'order' => ['open-telemetry/api', 'open-telemetry/sdk'],
            'constraint_warnings' => [],
            'release' => true,
            'completed' => true,
        ], $json);
        $this->assertStringContainsString('[DRY-RUN] no files were changed', $this->tester->getErrorOutput());
    }

    public function test_json_format_holds_the_report_in_markdown(): void
    {
        $this->monorepo(['src/API' => ['api', self::BREAKING . "\n[#7]: https://github.com/open-telemetry/opentelemetry-php/pull/7\n"]]);
        file_put_contents($this->root->url() . '/src/API/CHANGELOG.md', str_replace('- Dropped X.', '- Dropped X ([#7]).', $this->changelog('src/API')));
        $this->alias('src/API', 'open-telemetry/api', '1.10.x-dev');

        $this->assertSame(Command::SUCCESS, $this->prep(['--format' => 'json'], ['interactive' => false, 'capture_stderr_separately' => true]));

        $this->assertSame(<<<'MD'
            | Package               | Latest | Suggested | Reason                    |
            |-----------------------|--------|-----------|---------------------------|
            | opentelemetry-php/api | 1.10.1 | 1.11.0    | breaking changes recorded |

            **opentelemetry-php/api**
            - Dropped X (#7).

            Tag in this order: open-telemetry/api

            Branch aliases:
              open-telemetry/api: 1.10.x-dev -> 1.11.x-dev

            MD, json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['markdown']);
        $this->assertStringContainsString('| opentelemetry-php/api | 1.10.1 | 1.11.0    | breaking changes recorded |', $this->tester->getErrorOutput());
    }

    public function test_json_format_lists_changes_in_section_order_and_as_an_object_when_empty(): void
    {
        $this->monorepo([
            'src/API' => ['api', "# Changelog\n\n## Unreleased\n\n### Fixed\n\n- A bug.\n- Another.\n\n### Added\n\n- A feature.\n"],
            'src/Context' => ['context', self::EMPTY],
        ]);
        $this->releases['context'] = '1.4.0';

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true, '--format' => 'json'], ['capture_stderr_separately' => true]));

        $this->assertStringContainsString('"changes": {}', $this->tester->getDisplay());
        $json = json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['Added' => ['A feature.'], 'Fixed' => ['A bug.', 'Another.']], $json['packages'][0]['changes']);
    }

    public function test_json_format_is_printed_when_a_changelog_is_not_utf8(): void
    {
        $this->monorepo(['src/API' => ['api', "# Changelog\n\n## Unreleased\n\n### Fixed\n\n- Caf\xe9 bug.\n"]]);

        $this->prep(['--dry-run' => true, '--format' => 'json'], ['capture_stderr_separately' => true]);

        $json = json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['Fixed' => ["Caf\u{FFFD} bug."]], $json['packages'][0]['changes']);
    }

    public function test_json_format_with_nothing_to_release(): void
    {
        $this->monorepo(['src/API' => ['api', self::EMPTY]]);

        $this->assertSame(Command::SUCCESS, $this->prep(['--format' => 'json'], ['interactive' => false, 'capture_stderr_separately' => true]));

        $json = json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($json['release']);
        $this->assertNull($json['packages'][0]['version']);
        $this->assertStringContainsString('Nothing to release.', $this->tester->getErrorOutput());
    }

    public function test_json_format_reports_the_versions_chosen(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED], 'src/SDK' => ['sdk', self::FIXED]]);

        $this->assertSame(Command::SUCCESS, $this->prep(['--format' => 'json', '--set' => ['sdk=skip', 'api=1.11.0']], ['interactive' => false, 'capture_stderr_separately' => true]));

        $json = json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['1.11.0', null], array_column($json['packages'], 'version'));
        $this->assertSame(['set by --set', 'skipped by --set'], array_column($json['packages'], 'reason'));
        $this->assertTrue($json['release']);
    }

    public function test_json_format_is_printed_for_a_bad_option(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);

        $this->assertSame(Command::FAILURE, $this->prep(['--format' => 'json', '--date' => '3 November'], ['interactive' => false, 'capture_stderr_separately' => true]));

        $this->assertSame([
            'packages' => [],
            'order' => [],
            'constraint_warnings' => [],
            'release' => false,
            'completed' => false,
            'markdown' => '',
        ], json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('--date must be YYYY-MM-DD', $this->tester->getErrorOutput());
    }

    public function test_json_format_is_printed_for_an_unknown_set_package(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);

        $this->assertSame(Command::FAILURE, $this->prep(['--format' => 'json', '--set' => ['nope=1.0.0']], ['interactive' => false, 'capture_stderr_separately' => true]));

        $this->assertFalse(json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['completed']);
        $this->assertStringContainsString('nope', $this->tester->getErrorOutput());
    }

    public function test_json_format_lists_the_packages_when_one_fails(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED], 'src/SDK' => ['sdk', "# Changelog\n\n## Unreleased\n\n### Housekeeping\n\n- Tidied.\n"]]);

        $this->assertSame(Command::FAILURE, $this->prep(['--format' => 'json'], ['interactive' => false, 'capture_stderr_separately' => true]));

        $json = json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($json['completed']);
        $this->assertSame(['open-telemetry/api', 'open-telemetry/sdk'], array_column($json['packages'], 'package'));
        $this->assertStringContainsString('Housekeeping', $this->tester->getErrorOutput());
    }

    public function test_json_format_is_printed_when_the_prep_crashes(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);
        $this->readError = new \TypeError('Cannot assign null to property');

        $this->assertSame(Command::FAILURE, $this->prep(['--format' => 'json'], ['interactive' => false, 'capture_stderr_separately' => true]));

        $this->assertFalse(json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['completed']);
        $this->assertStringContainsString('Cannot assign null to property', $this->tester->getErrorOutput());
    }

    public function test_json_format_is_printed_when_a_lookup_throws(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);
        $this->latestStatus = 500;

        $this->assertSame(Command::FAILURE, $this->prep(['--format' => 'json'], ['interactive' => false, 'capture_stderr_separately' => true]));

        $this->assertFalse(json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['completed']);
        $this->assertStringContainsString('releases?per_page=100: 500', $this->tester->getErrorOutput());
    }

    public function test_dashboard_format_prints_only_the_issue_body_on_stdout(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED . "\n[#7]: https://github.com/open-telemetry/opentelemetry-php/pull/7\n"], 'src/Context' => ['context', self::EMPTY]]);
        file_put_contents($this->root->url() . '/src/API/CHANGELOG.md', str_replace('- A bug.', '- A bug ([#7]).', $this->changelog('src/API')));
        $this->releases['context'] = '1.4.0';
        $this->head = 'def456';

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true, '--format' => 'dashboard'], ['interactive' => false, 'capture_stderr_separately' => true]));

        $body = $this->tester->getDisplay();
        $this->assertStringStartsWith('Release dashboard for [open-telemetry/opentelemetry-php](https://github.com/open-telemetry/opentelemetry-php).', $body);
        $this->assertStringContainsString("1 package would be released from `main` at [def456](https://github.com/open-telemetry/opentelemetry-php/commit/def456).\n\n| Package | Latest | Next | Changes |", $body);
        $this->assertStringContainsString('| [api](https://github.com/open-telemetry/opentelemetry-php/blob/def456/src/API/CHANGELOG.md) | [1.10.1](https://github.com/opentelemetry-php/api/releases/tag/1.10.1) | 1.10.2 | 1 fixed |', $body);
        $this->assertStringContainsString('No changes: context.', $body);
        $this->assertStringContainsString("<details><summary>api 1.10.2</summary>\n\n#### Fixed\n\n- A bug (#7).\n\n</details>\n", $body);
        $this->assertStringContainsString('[DRY-RUN] no files were changed', $this->tester->getErrorOutput());
    }

    public function test_dashboard_format_links_contrib_references_to_contrib(): void
    {
        $this->monorepo(['src/Logs/Monolog' => ['contrib-logger-monolog', "# Changelog\n\n## Unreleased\n\n### Fixed\n\n- A bug ([#7]).\n\n[#7]: https://github.com/open-telemetry/opentelemetry-php-contrib/pull/7\n"]], 'open-telemetry/opentelemetry-php-contrib');
        $this->releases = ['contrib-logger-monolog' => '1.0.0'];

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true, '--format' => 'dashboard'], ['interactive' => false, 'capture_stderr_separately' => true]));

        $this->assertStringContainsString('- A bug (#7).', $this->tester->getDisplay());
    }

    public function test_dashboard_in_another_tracker_links_only_that_trackers_references_bare(): void
    {
        $this->monorepo(['src/Logs/Monolog' => ['contrib-logger-monolog', "# Changelog\n\n## Unreleased\n\n### Fixed\n\n- A bug ([#7]), after [#9].\n\n[#7]: https://github.com/open-telemetry/opentelemetry-php-contrib/pull/7\n[#9]: https://github.com/open-telemetry/opentelemetry-php/issues/9\n"]], 'open-telemetry/opentelemetry-php-contrib');
        $this->releases = ['contrib-logger-monolog' => '1.0.0'];

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true, '--format' => 'dashboard', '--tracker' => 'open-telemetry/opentelemetry-php'], ['interactive' => false, 'capture_stderr_separately' => true]));

        $this->assertStringContainsString('- A bug ([#7](https://github.com/open-telemetry/opentelemetry-php-contrib/pull/7)), after #9.', $this->tester->getDisplay());
    }

    public function test_tracker_must_be_a_repository(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);

        $this->assertSame(Command::FAILURE, $this->prep(['--dry-run' => true, '--format' => 'dashboard', '--tracker' => 'opentelemetry-php'], ['interactive' => false, 'capture_stderr_separately' => true]));

        $this->assertSame('', $this->tester->getDisplay());
        $this->assertStringContainsString('--tracker must be <org>/<project>', $this->tester->getErrorOutput());
    }

    public function test_dashboard_format_prints_nothing_on_stdout_when_the_prep_fails(): void
    {
        $this->monorepo(['src/API' => ['api', "# Changelog\n\n## Unreleased\n\n### Housekeeping\n\n- Tidied.\n"]]);

        $this->assertSame(Command::FAILURE, $this->prep(['--dry-run' => true, '--format' => 'dashboard'], ['interactive' => false, 'capture_stderr_separately' => true]));

        $this->assertSame('', $this->tester->getDisplay());
        $this->assertStringContainsString('Housekeeping', $this->tester->getErrorOutput());
    }

    public function test_dashboard_format_prints_nothing_on_stdout_when_the_prep_crashes(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);
        $this->readError = new \TypeError('Cannot assign null to property');

        $this->assertSame(Command::FAILURE, $this->prep(['--dry-run' => true, '--format' => 'dashboard'], ['interactive' => false, 'capture_stderr_separately' => true]));

        $this->assertSame('', $this->tester->getDisplay());
        $this->assertStringContainsString('Cannot assign null to property', $this->tester->getErrorOutput());
    }

    public function test_dashboard_format_needs_dry_run(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);

        $this->assertSame(Command::FAILURE, $this->prep(['--format' => 'dashboard'], ['interactive' => false, 'capture_stderr_separately' => true]));

        $this->assertSame('', $this->tester->getDisplay());
        $this->assertStringContainsString('--format=dashboard needs --dry-run', $this->tester->getErrorOutput());
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
    }

    public function test_unknown_format_fails(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);

        $this->assertSame(Command::FAILURE, $this->prep(['--format' => 'yaml'], ['interactive' => false]));
        $this->assertStringContainsString('--format must be text, markdown, json or dashboard', $this->tester->getDisplay());
    }

    public function test_nested_bullets_in_a_warning_stay_nested(): void
    {
        $nested = "# Changelog\n\n## Unreleased\n\n### Breaking changes\n\n- Dropped:\n  - X\n  - Y\n\n## 1.0.0 and earlier\n\nSee releases.\n";
        $this->monorepo(['src/API' => ['api', $nested]]);

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true, '--format' => 'markdown']));
        $this->assertStringContainsString("- Dropped:\n  - X\n  - Y\n", $this->tester->getDisplay());
    }

    public function test_tag_order_is_printed_when_a_package_needs_anothers_new_version(): void
    {
        $this->monorepo(['src/API' => ['api', self::ADDED], 'src/SDK' => ['sdk', self::ADDED]]);
        $this->composer('src/API', 'open-telemetry/api', []);
        $this->composer('src/SDK', 'open-telemetry/sdk', ['open-telemetry/api' => '^1.11']);

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true]));
        $this->assertStringContainsString('Tag in this order: open-telemetry/api, open-telemetry/sdk', $this->tester->getDisplay());
    }

    public function test_forced_major_warns_about_a_dependent_whose_constraint_excludes_it(): void
    {
        $this->releases['sdk'] = '1.16.0';
        $this->monorepo(['src/SDK' => ['sdk', self::BREAKING], 'src/Exporter' => ['exporter', self::EMPTY]]);
        $this->releases['exporter'] = '1.4.0';
        $this->composer('src/SDK', 'open-telemetry/sdk', []);
        $this->composer('src/Exporter', 'open-telemetry/exporter', ['open-telemetry/sdk' => '^1.16']);

        $this->assertSame(Command::SUCCESS, $this->prep(['--set' => ['sdk=2.0.0'], '--dry-run' => true]));
        $this->assertStringContainsString('open-telemetry/exporter requires open-telemetry/sdk ^1.16, which excludes 2.0.0', $this->tester->getDisplay());
    }

    public function test_tag_order_lists_packages_without_dependencies_between_them(): void
    {
        $this->monorepo(['src/API' => ['api', self::ADDED]]);

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true]));
        $this->assertStringContainsString('Tag in this order: open-telemetry/api', $this->tester->getDisplay());
    }

    public function test_tag_order_follows_package_dependency_attributes(): void
    {
        $this->releases = ['configuration' => '0.9.0', 'exporter' => '1.4.0'];
        $this->monorepo(['src/Config/SDK' => ['configuration', self::ADDED], 'src/Contrib/Otlp' => ['exporter', self::ADDED]]);
        $this->composer('src/Config/SDK', 'open-telemetry/sdk-configuration', []);
        $this->composer('src/Contrib/Otlp', 'open-telemetry/exporter-otlp', []);
        $this->dependencies = new ProviderDependencies([
            new ProviderDependency('Provider', 'open-telemetry/exporter-otlp', '^1.5', 'src/Config/SDK/Provider.php'),
        ]);

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true]));
        $this->assertStringContainsString(
            'Tag in this order: open-telemetry/exporter-otlp, open-telemetry/sdk-configuration',
            $this->tester->getDisplay()
        );
    }

    public function test_package_dependency_attributes_that_cannot_be_read_fail_before_prompting(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);
        $this->readError = new RuntimeException('vfs://root/vendor/autoload.php not found, run `composer install` in vfs://root first');

        $this->assertSame(Command::FAILURE, $this->prep([], ['inputs' => ['']]));
        $this->assertStringContainsString('composer install', $this->tester->getDisplay());
        $this->assertStringNotContainsString('Version to release', $this->tester->getDisplay());
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
    }

    public function test_alias_moves_to_the_new_minor(): void
    {
        $this->monorepo(['src/API' => ['api', self::ADDED]]);
        $this->alias('src/API', 'open-telemetry/api', '1.10.x-dev');

        $this->assertSame(Command::SUCCESS, $this->prep([], ['interactive' => false]));
        $this->assertSame('1.11.x-dev', $this->branchAlias('src/API'));
        $this->assertStringContainsString('open-telemetry/api: 1.10.x-dev -> 1.11.x-dev', $this->tester->getDisplay());
    }

    public function test_alias_that_covers_the_new_version_is_left_alone(): void
    {
        $this->monorepo(['src/API' => ['api', self::ADDED]]);
        $this->alias('src/API', 'open-telemetry/api', '1.x-dev');

        $this->assertSame(Command::SUCCESS, $this->prep([], ['interactive' => false]));
        $this->assertSame('1.x-dev', $this->branchAlias('src/API'));
        $this->assertStringNotContainsString('1.x-dev ->', $this->tester->getDisplay());
    }

    public function test_alias_ahead_of_the_chosen_version_is_lowered_with_a_warning(): void
    {
        $this->releases = ['configuration' => '0.9.0'];
        $this->monorepo(['src/Config/SDK' => ['configuration', self::ADDED]]);
        $this->alias('src/Config/SDK', 'open-telemetry/sdk-configuration', '1.0.x-dev');

        $this->assertSame(Command::SUCCESS, $this->prep(['--set' => ['configuration=0.10.0']], ['interactive' => false]));
        $this->assertSame('0.10.x-dev', $this->branchAlias('src/Config/SDK'));
        $this->assertStringContainsString('open-telemetry/sdk-configuration: 1.0.x-dev -> 0.10.x-dev, lowered', $this->tester->getDisplay());
    }

    public function test_set_prepares_a_pre_release(): void
    {
        $this->releases = ['configuration' => '0.12.0'];
        $this->monorepo(['src/Config/SDK' => ['configuration', self::ADDED]]);
        $this->alias('src/Config/SDK', 'open-telemetry/sdk-configuration', '0.12.x-dev');

        $this->assertSame(Command::SUCCESS, $this->prep(['--set' => ['configuration=1.0.0-RC1']], ['interactive' => false]));
        $this->assertStringContainsString("## Unreleased\n\n## 1.0.0-RC1 - 2026-11-03\n", $this->changelog('src/Config/SDK'));
        $this->assertSame('1.0.x-dev', $this->branchAlias('src/Config/SDK'));
    }

    public function test_final_release_after_a_pre_release_keeps_its_alias(): void
    {
        $this->releases = ['configuration' => '1.0.0-RC1'];
        $this->monorepo(['src/Config/SDK' => ['configuration', self::ADDED]]);
        $this->alias('src/Config/SDK', 'open-telemetry/sdk-configuration', '1.0.x-dev');

        $this->assertSame(Command::SUCCESS, $this->prep(['--set' => ['configuration=1.0.0']], ['interactive' => false]));
        $this->assertStringContainsString('## 1.0.0 - 2026-11-03', $this->changelog('src/Config/SDK'));
        $this->assertSame('1.0.x-dev', $this->branchAlias('src/Config/SDK'));
        $this->assertStringNotContainsString('major release', $this->tester->getDisplay());
    }

    public function test_package_skipped_at_the_prompt_keeps_its_alias(): void
    {
        $this->monorepo(['src/API' => ['api', self::ADDED]]);
        $this->alias('src/API', 'open-telemetry/api', '1.10.x-dev');

        $this->assertSame(Command::SUCCESS, $this->prep([], ['inputs' => ['skip']]));
        $this->assertSame('1.10.x-dev', $this->branchAlias('src/API'));
    }

    public function test_dry_run_reports_the_alias_and_replace_changes_and_writes_nothing(): void
    {
        $this->monorepo(['src/API' => ['api', self::ADDED]]);
        $this->alias('src/API', 'open-telemetry/api', '1.10.x-dev');
        $this->root(['open-telemetry/api' => '1.0.x-dev']);

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true]));
        $this->assertSame('1.10.x-dev', $this->branchAlias('src/API'));
        $this->assertSame(['open-telemetry/api' => '1.0.x-dev'], $this->replace());
        $display = $this->tester->getDisplay();
        $this->assertStringContainsString('open-telemetry/api: 1.10.x-dev -> 1.11.x-dev', $display);
        $this->assertStringContainsString('open-telemetry/api: 1.0.x-dev -> 1.11.x-dev', $display);
    }

    public function test_root_replace_follows_the_alias_of_every_split_package(): void
    {
        $this->monorepo(['src/API' => ['api', self::ADDED], 'src/SDK' => ['sdk', self::EMPTY]]);
        $this->alias('src/API', 'open-telemetry/api', '1.10.x-dev');
        $this->alias('src/SDK', 'open-telemetry/sdk', '1.16.x-dev');
        $this->root([
            'open-telemetry/api' => '1.0.x-dev',
            'open-telemetry/sdk' => '1.0.x-dev',
            'open-telemetry/sdk-contrib' => '1.0.x-dev',
        ]);

        $this->assertSame(Command::SUCCESS, $this->prep([], ['interactive' => false]));
        $this->assertSame([
            'open-telemetry/api' => '1.11.x-dev',
            'open-telemetry/sdk' => '1.16.x-dev',
            'open-telemetry/sdk-contrib' => '1.0.x-dev',
        ], $this->replace());
    }

    public function test_checkout_containing_the_branch_tip_passes(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);

        $this->assertSame(Command::SUCCESS, $this->prep([], ['interactive' => false]));
        $this->assertContains('https://api.github.com/repos/open-telemetry/opentelemetry-php/git/ref/heads/main', $this->requests);
        $this->assertSame([[$this->root->url(), 'abc123', 'HEAD']], $this->ancestorChecks);
        $this->assertStringContainsString('## 1.10.2 - 2026-11-03', $this->changelog('src/API'));
    }

    public function test_checkout_of_neither_monorepo_fails_naming_its_project(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]], 'acme/monorepo');

        $this->assertSame(Command::FAILURE, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString(
            'is not a checkout of open-telemetry/opentelemetry-php or open-telemetry/opentelemetry-php-contrib: its .gitsplit.yml project_url names acme/monorepo',
            $this->tester->getDisplay()
        );
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
    }

    public function test_checkout_without_the_branch_tip_fails_and_says_to_fetch(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);
        $this->tipIsLocal = false;

        $this->assertSame(Command::FAILURE, $this->prep([], ['inputs' => ['']]));
        $display = $this->tester->getDisplay();
        $this->assertStringContainsString('abc123', $display);
        $this->assertStringContainsString('open-telemetry/opentelemetry-php main', $display);
        $this->assertStringContainsStringIgnoringCase('fetch', $display);
        $this->assertStringNotContainsString('Version to release', $display);
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
    }

    public function test_checkout_behind_the_branch_tip_fails(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);
        $this->tipIsAncestor = false;

        $this->assertSame(Command::FAILURE, $this->prep([], ['inputs' => ['']]));
        $display = $this->tester->getDisplay();
        $this->assertStringContainsString('abc123', $display);
        $this->assertStringContainsStringIgnoringCase('rebase', $display);
        $this->assertStringNotContainsString('Version to release', $display);
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
    }

    public function test_uncommitted_changes_do_not_stop_a_prep(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);
        $this->changes = [' M src/API/composer.json'];

        $this->assertSame(Command::SUCCESS, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString('## 1.10.2 - 2026-11-03', $this->changelog('src/API'));
    }

    public function test_dry_run_warns_about_a_checkout_behind_the_branch_tip(): void
    {
        $this->monorepo(['src/API' => ['api', self::ADDED]]);
        $this->tipIsAncestor = false;

        $this->assertSame(Command::SUCCESS, $this->prep(['--dry-run' => true]));
        $display = $this->tester->getDisplay();
        $this->assertStringContainsString('[DRY-RUN]', $display);
        $this->assertStringContainsString('abc123', $display);
        $this->assertStringContainsString('1.11.0', $display);
        $this->assertSame(self::ADDED, $this->changelog('src/API'));
    }

    public function test_branch_option_picks_the_branch_looked_up(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);

        $this->assertSame(Command::SUCCESS, $this->prep(['--branch' => '1.x'], ['interactive' => false]));
        $this->assertContains('https://api.github.com/repos/open-telemetry/opentelemetry-php/git/ref/heads/1.x', $this->requests);
        $this->assertNotContains('https://api.github.com/repos/open-telemetry/opentelemetry-php/git/ref/heads/main', $this->requests);
    }

    public function test_contrib_checkout_is_checked_against_contrib(): void
    {
        $this->monorepo(['src/Instrumentation/Laravel' => ['contrib-auto-laravel', self::FIXED]], 'open-telemetry/opentelemetry-php-contrib');
        $this->releases = ['contrib-auto-laravel' => '1.0.0'];

        $this->assertSame(Command::SUCCESS, $this->prep([], ['interactive' => false]));
        $this->assertContains('https://api.github.com/repos/open-telemetry/opentelemetry-php-contrib/git/ref/heads/main', $this->requests);
    }

    public function test_checkout_of_an_unknown_monorepo_fails(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]], 'acme/monorepo');

        $this->assertSame(Command::FAILURE, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString('acme/monorepo', $this->tester->getDisplay());
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
    }

    public function test_checkout_without_a_project_url_fails_naming_gitsplit(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]], null);

        $this->assertSame(Command::FAILURE, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString(
            'is not a checkout of open-telemetry/opentelemetry-php or open-telemetry/opentelemetry-php-contrib: its .gitsplit.yml has no project_url',
            $this->tester->getDisplay()
        );
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
        $this->assertSame([], $this->requests);
    }

    public function test_checkout_without_a_root_composer_json_is_prepared(): void
    {
        $this->monorepo(['src/API' => ['api', self::ADDED]]);
        $this->alias('src/API', 'open-telemetry/api', '1.10.x-dev');

        $this->assertSame(Command::SUCCESS, $this->prep([], ['interactive' => false]));
        $this->assertSame('1.11.x-dev', $this->branchAlias('src/API'));
        $this->assertFileDoesNotExist($this->root->url() . '/composer.json');
        $this->assertStringNotContainsString('Root replace', $this->tester->getDisplay());
    }

    public function test_failed_branch_lookup_fails(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);
        $this->tip = null;

        $this->assertSame(Command::FAILURE, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString('main', $this->tester->getDisplay());
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
    }

    public function test_checkout_git_cannot_read_fails(): void
    {
        $this->monorepo(['src/API' => ['api', self::FIXED]]);
        $this->gitError = new RuntimeException('fatal: not a git repository (or any of the parent directories): .git');

        $this->assertSame(Command::FAILURE, $this->prep([], ['interactive' => false]));
        $this->assertStringContainsString('fatal: not a git repository', $this->tester->getDisplay());
        $this->assertSame(self::FIXED, $this->changelog('src/API'));
    }

    /**
     * A checkout without a root composer.json, as contrib's can be. root() adds one.
     *
     * @param array<string, array{0: string, 1: ?string}> $packages prefix => [downstream project, changelog]
     * @param ?string $repository the monorepo its .gitsplit.yml names, or null for no project_url
     */
    private function monorepo(array $packages, ?string $repository = 'open-telemetry/opentelemetry-php'): void
    {
        $splits = '';
        foreach ($packages as $prefix => [$project, $changelog]) {
            $splits .= "  - prefix: \"{$prefix}\"\n    target: \"https://\${GH_TOKEN}@github.com/opentelemetry-php/{$project}.git\"\n";
            if ($changelog !== null) {
                $dir = $this->root->url() . '/' . $prefix;
                is_dir($dir) || mkdir($dir, 0o777, true);
                file_put_contents("{$dir}/CHANGELOG.md", $changelog);
            }
        }
        $project = $repository === null ? '' : "project_url: \"https://github.com/{$repository}.git\"\n";
        file_put_contents($this->root->url() . '/.gitsplit.yml', "{$project}splits:\n{$splits}");
    }

    /**
     * @param array<string, string> $require
     */
    private function composer(string $prefix, string $name, array $require): void
    {
        file_put_contents(
            $this->root->url() . "/{$prefix}/composer.json",
            json_encode(['name' => $name, 'require' => (object) $require])
        );
    }

    private function alias(string $prefix, string $name, string $alias): void
    {
        file_put_contents(
            $this->root->url() . "/{$prefix}/composer.json",
            json_encode(['name' => $name, 'extra' => ['branch-alias' => ['dev-main' => $alias]]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
    }

    /**
     * @param array<string, string> $replace
     */
    private function root(array $replace): void
    {
        file_put_contents(
            $this->root->url() . '/composer.json',
            json_encode(['name' => 'open-telemetry/opentelemetry', 'replace' => $replace], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
    }

    private function branchAlias(string $prefix): mixed
    {
        return json_decode((string) file_get_contents($this->root->url() . "/{$prefix}/composer.json"), true)['extra']['branch-alias']['dev-main'] ?? null;
    }

    private function replace(): mixed
    {
        return json_decode((string) file_get_contents($this->root->url() . '/composer.json'), true)['replace'] ?? null;
    }

    private function fragment(string $prefix, string $name, string $content): void
    {
        $file = $this->root->url() . "/{$prefix}/.changelog/{$name}";
        is_dir(dirname($file)) || mkdir(dirname($file), 0o777, true);
        file_put_contents($file, $content);
    }

    private function hasFragment(string $prefix, string $name): bool
    {
        return is_file($this->root->url() . "/{$prefix}/.changelog/{$name}");
    }

    private function changelog(string $prefix): string
    {
        return (string) file_get_contents($this->root->url() . "/{$prefix}/CHANGELOG.md");
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $options CommandTester options: interactive, inputs
     */
    private function prep(array $input, array $options = []): int
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('sendRequest')->willReturnCallback(function (RequestInterface $request): Response {
            $url = (string) $request->getUri();
            $this->requests[] = $url;
            if (preg_match('#/git/ref/heads/(.+)$#', $url, $m) === 1) {
                return $this->tip === null
                    ? new Response(500)
                    : new Response(200, [], json_encode(['ref' => "refs/heads/{$m[1]}", 'object' => ['sha' => $this->tip]]));
            }
            if (preg_match('#/repos/open-telemetry/opentelemetry-php/commits/([^/]+)/pulls$#', $url, $m) === 1) {
                return isset($this->pulls[$m[1]])
                    ? new Response(200, [], json_encode(array_map(static fn (int $n): array => ['number' => $n, 'merged_at' => '2026-11-01T00:00:00Z'], $this->pulls[$m[1]])))
                    : new Response(422, [], json_encode(['message' => "No commit found for SHA: {$m[1]}"]));
            }
            if (preg_match('#/repos/opentelemetry-php/[^/]+$#', $url) === 1) {
                return new Response(200, [], json_encode(['full_name' => substr($url, strlen('https://api.github.com/repos/'))]));
            }
            if ($this->latestStatus !== 200) {
                return new Response($this->latestStatus);
            }
            preg_match('#/repos/opentelemetry-php/([^/]+)/releases\?#', $url, $m);
            $tag = $this->releases[$m[1] ?? ''] ?? null;

            return new Response(200, [], json_encode($tag === null ? [] : [['tag_name' => $tag, 'created_at' => '2026-01-01T00:00:00Z', 'draft' => false]]));
        });
        $reader = $this->createMock(PackageDependencyReader::class);
        $reader->method('read')->willReturnCallback(fn (): ProviderDependencies => $this->readError !== null
            ? throw $this->readError
            : $this->dependencies);
        $git = $this->createMock(GitRunner::class);
        $git->method('hasCommit')->willReturnCallback(fn (): bool => $this->gitError !== null
            ? throw $this->gitError
            : $this->tipIsLocal);
        $git->method('isAncestor')->willReturnCallback(function (string ...$args): bool {
            $this->ancestorChecks[] = $args;

            return $this->tipIsAncestor;
        });
        $git->method('changes')->willReturnCallback(fn (): array => $this->changes);
        $git->method('head')->willReturnCallback(fn (): string => $this->head);
        $git->method('isShallow')->willReturnCallback(fn (): bool => $this->shallow);
        $git->method('addedBy')->willReturnCallback(function (string $path, string $directory): array {
            $this->historyRead = true;

            return array_filter($this->added, static fn (string $file): bool => str_starts_with($file, rtrim($directory, '/') . '/'), ARRAY_FILTER_USE_KEY);
        });
        $this->tester = new CommandTester(new ReleasePrepCommand(new GitHub($client), $reader, $git));
        $inputs = $options['inputs'] ?? [];
        unset($options['inputs']);
        $inputs !== [] && $this->tester->setInputs($inputs);

        return $this->tester->execute(
            $input + ['--path' => $this->root->url(), '--date' => self::DATE],
            $options
        );
    }
}
