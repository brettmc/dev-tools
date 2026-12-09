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
        (new Process(['rm', '-rf', $this->dir]))->mustRun();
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
                str_ends_with($url, '/releases/latest') => new Response(200, [], json_encode(['tag_name' => '1.0.0', 'created_at' => '2026-12-01T00:00:00Z'])),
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
