<?php

declare(strict_types=1);

namespace OpenTelemetry\DevTools\Tests\Integration\Console\Command\Release;

use Nyholm\Psr7\Response;
use OpenTelemetry\DevTools\Console\Command\Release\ReleasePrepCommand;
use OpenTelemetry\DevTools\Console\Release\GitHub;
use OpenTelemetry\DevTools\Package\Changelog\ChangelogReleases;
use OpenTelemetry\DevTools\Package\Spi\PackageDependencyReader;
use OpenTelemetry\DevTools\Package\Spi\ProviderDependencies;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

/**
 * @covers \OpenTelemetry\DevTools\Console\Command\Release\ReleasePrepCommand
 */
class ReleasePrepFragmentsTest extends TestCase
{
    private const DEFINITION_1 = "[#1]: https://github.com/open-telemetry/opentelemetry-php/pull/1\n";

    private string $dir;
    /** @var array<string, int> the pull request that merged each squashed commit */
    private array $pulls = [];
    /** @var list<string> directories outside the checkout, removed after each test */
    private array $cleanup = [];
    private CommandTester $tester;

    #[\Override]
    public function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/release-prep-fragments-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->write('.gitsplit.yml', <<<'YAML'
            project_url: "https://github.com/open-telemetry/opentelemetry-php.git"
            splits:
              - prefix: "src/SDK"
                target: "https://${GH_TOKEN}@github.com/opentelemetry-php/sdk.git"
            YAML);
        $this->write('src/SDK/composer.json', '{"name": "open-telemetry/sdk"}');
        $this->write('src/SDK/a.php', '<?php');
        $this->write('src/SDK/CHANGELOG.md', "# Changelog\n\n## Unreleased\n\n### Fixed\n\n- An old fix ([#1]).\n\n" . self::DEFINITION_1);
        $this->git('init', '--quiet', '--initial-branch=main');
        $this->git('config', 'user.name', 'test');
        $this->git('config', 'user.email', 'test@example.com');
        $this->commit('Initial');
    }

    #[\Override]
    public function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir, ...$this->cleanup]))->mustRun();
    }

    public function test_fragments_from_branches_open_across_a_release_merge_cleanly_and_are_released(): void
    {
        $this->git('switch', '--quiet', '-c', 'fix-a');
        $this->write('src/SDK/a.php', '<?php // a');
        $this->write('src/SDK/.changelog/fix-a.md', "### Fixed\n\n- Fix A.\n");
        $this->commit('Fix A');
        $this->git('switch', '--quiet', 'main');
        $this->git('switch', '--quiet', '-c', 'fix-b');
        $this->write('src/SDK/b.php', '<?php // b');
        $this->write('src/SDK/.changelog/fix-b.md', "### Fixed\n\n- Fix B.\n");
        $this->commit('Fix B');
        $this->git('switch', '--quiet', 'main');

        $this->write('src/SDK/CHANGELOG.md', "# Changelog\n\n## Unreleased\n\n## 1.0.0 - 2026-12-01\n\n### Fixed\n\n- An old fix ([#1]).\n\n" . self::DEFINITION_1);
        $this->commit('Release (#5)');
        $this->squash('fix-a', 'Fix A', 10);
        $this->squash('fix-b', 'Fix B', 11);

        $this->assertSame(Command::SUCCESS, $this->prep(), $this->tester->getDisplay());
        $this->assertSame(
            "# Changelog\n\n## Unreleased\n\n## 1.0.1 - 2026-12-09\n\n### Fixed\n\n- Fix A ([#10]).\n- Fix B ([#11]).\n\n"
            . "## 1.0.0 - 2026-12-01\n\n### Fixed\n\n- An old fix ([#1]).\n\n" . self::DEFINITION_1
            . "[#10]: https://github.com/open-telemetry/opentelemetry-php/pull/10\n"
            . "[#11]: https://github.com/open-telemetry/opentelemetry-php/pull/11\n",
            (string) file_get_contents($this->dir . '/src/SDK/CHANGELOG.md'),
        );
        $this->assertSame(
            "### Fixed\n\n- Fix A ([#10]).\n- Fix B ([#11]).\n\n"
            . "[#10]: https://github.com/open-telemetry/opentelemetry-php/pull/10\n"
            . '[#11]: https://github.com/open-telemetry/opentelemetry-php/pull/11',
            (new ChangelogReleases((string) file_get_contents($this->dir . '/src/SDK/CHANGELOG.md')))->notes('1.0.1'),
        );
        $this->assertFileDoesNotExist($this->dir . '/src/SDK/.changelog/fix-a.md');
        $this->assertFileDoesNotExist($this->dir . '/src/SDK/.changelog/fix-b.md');
    }

    public function test_a_fragment_directory_linked_outside_the_checkout_is_refused(): void
    {
        $outside = $this->outside();
        file_put_contents("{$outside}/fix.md", "### Fixed\n\n- A fix.\n");
        symlink($outside, $this->dir . '/src/SDK/.changelog');
        $changelog = (string) file_get_contents($this->dir . '/src/SDK/CHANGELOG.md');

        $this->assertSame(Command::FAILURE, $this->prep());
        $this->assertStringContainsString('src/SDK/.changelog resolves outside', $this->tester->getDisplay());
        $this->assertFileExists("{$outside}/fix.md");
        $this->assertSame($changelog, (string) file_get_contents($this->dir . '/src/SDK/CHANGELOG.md'));
    }

    public function test_a_fragment_linked_outside_the_checkout_is_refused(): void
    {
        $outside = $this->outside();
        file_put_contents("{$outside}/secret.md", "### Fixed\n\n- A secret.\n");
        mkdir($this->dir . '/src/SDK/.changelog');
        symlink("{$outside}/secret.md", $this->dir . '/src/SDK/.changelog/fix.md');
        $changelog = (string) file_get_contents($this->dir . '/src/SDK/CHANGELOG.md');

        $this->assertSame(Command::FAILURE, $this->prep());
        $this->assertStringContainsString('src/SDK/.changelog/fix.md resolves outside', $this->tester->getDisplay());
        $this->assertSame($changelog, (string) file_get_contents($this->dir . '/src/SDK/CHANGELOG.md'));
    }

    private function outside(): string
    {
        $outside = "{$this->dir}-outside";
        mkdir($outside);
        $this->cleanup[] = $outside;

        return $outside;
    }

    private function prep(): int
    {
        $tip = trim($this->git('rev-parse', 'HEAD'));
        $client = $this->createMock(ClientInterface::class);
        $pulls = $this->pulls;
        $client->method('sendRequest')->willReturnCallback(static function (RequestInterface $request) use ($tip, $pulls): Response {
            $url = (string) $request->getUri();
            if (preg_match('#/commits/([0-9a-f]+)/pulls$#', $url, $m) === 1 && isset($pulls[$m[1]])) {
                return new Response(200, [], json_encode([['number' => $pulls[$m[1]], 'merged_at' => '2026-12-05T00:00:00Z']]));
            }

            return match (true) {
                str_ends_with($url, '/git/ref/heads/main') => new Response(200, [], json_encode(['ref' => 'refs/heads/main', 'object' => ['sha' => $tip]])),
                str_ends_with($url, '/releases?per_page=100') => new Response(200, [], json_encode([['tag_name' => '1.0.0', 'created_at' => '2026-12-01T00:00:00Z', 'draft' => false]])),
                default => new Response(404),
            };
        });
        $reader = $this->createMock(PackageDependencyReader::class);
        $reader->method('read')->willReturn(new ProviderDependencies());
        $this->tester = new CommandTester(new ReleasePrepCommand(new GitHub($client), $reader));

        return $this->tester->execute(['--path' => $this->dir, '--date' => '2026-12-09'], ['interactive' => false]);
    }

    private function squash(string $branch, string $title, int $pull): void
    {
        $this->git('merge', '--squash', '--quiet', $branch);
        $this->commit("{$title} (#{$pull})");
        $this->pulls[trim($this->git('rev-parse', 'HEAD'))] = $pull;
    }

    private function write(string $file, string $content): void
    {
        is_dir(dirname("{$this->dir}/{$file}")) || mkdir(dirname("{$this->dir}/{$file}"), 0o777, true);
        file_put_contents("{$this->dir}/{$file}", $content);
    }

    private function commit(string $message): void
    {
        $this->git('add', '--all');
        $this->git('commit', '--quiet', '-m', $message);
    }

    private function git(string ...$args): string
    {
        return (new Process(['git', ...$args], $this->dir))->mustRun()->getOutput();
    }
}
