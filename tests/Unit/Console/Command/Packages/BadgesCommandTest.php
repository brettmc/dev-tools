<?php

declare(strict_types=1);

namespace OpenTelemetry\DevTools\Tests\Unit\Console\Command\Packages;

use OpenTelemetry\DevTools\Console\Command\Packages\BadgesCommand;
use OpenTelemetry\DevTools\Package\Badges\Badges;
use OpenTelemetry\DevTools\Package\Badges\Package;
use OpenTelemetry\DevTools\Tests\Unit\Behavior\UsesVfsConstants;
use OpenTelemetry\DevTools\Tests\Unit\Behavior\UsesVfsTrait;
use org\bovigo\vfs\vfsStream;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @covers \OpenTelemetry\DevTools\Console\Command\Packages\BadgesCommand
 */
class BadgesCommandTest extends TestCase
{
    use UsesVfsTrait;

    private const REPOSITORY = 'open-telemetry/opentelemetry-php-contrib';
    private const WORKFLOW = 'project-{slug}.yml';

    private string $path;

    #[\Override]
    public function setUp(): void
    {
        $this->setUpVcs();
        $this->path = vfsStream::url(UsesVfsConstants::ROOT_DIR);
        $this->write('.gitsplit.yml', 'project_url: "https://github.com/' . self::REPOSITORY . ".git\"\nsplits:\n"
            . "  - prefix: \"src/Symfony\"\n    target: \"https://github.com/opentelemetry-php/contrib-symfony.git\"\n"
            . "  - prefix: \"src/Aws\"\n    target: \"https://github.com/opentelemetry-php/contrib-aws.git\"\n");
        foreach (['src/Symfony', 'src/Aws'] as $prefix) {
            $this->write("{$prefix}/composer.json", '{}');
            $this->write("{$prefix}/README.md", "# Package\n\n" . self::markers('package-badges') . "\nUsage\n");
        }
        $this->write('src/Aws/phpunit.xml.dist', '');
        $this->write('README.md', "# Contrib\n\n" . self::markers('package-table') . "\n## Usage\n");
    }

    public function test_it_lists_the_packages_and_whether_their_coverage_is_measured(): void
    {
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['--path' => $this->path, '--workflow' => self::WORKFLOW]));
        $this->assertMatchesRegularExpression('/\| Symfony\s+\| not measured\s+\|/', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/\| Aws\s+\| flag Aws\s+\|/', $tester->getDisplay());
    }

    public function test_write_fills_each_packages_badges_and_the_root_table(): void
    {
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['--path' => $this->path, '--workflow' => self::WORKFLOW, '--write' => true]));

        $badges = new Badges(self::REPOSITORY, self::WORKFLOW, Badges::FLAG);
        $aws = new Package('src/Aws', 'Aws');
        $symfony = new Package('src/Symfony', null);
        $this->assertSame("# Package\n\n" . self::markers('package-badges', $badges->block($aws)) . "\nUsage\n", $this->read('src/Aws/README.md'));
        $this->assertSame("# Package\n\n" . self::markers('package-badges', $badges->block($symfony)) . "\nUsage\n", $this->read('src/Symfony/README.md'));
        $this->assertSame("# Contrib\n\n" . self::markers('package-table', $badges->table([$symfony, $aws])) . "\n## Usage\n", $this->read('README.md'));
        $this->assertStringContainsString('Updated src/Aws/README.md', $tester->getDisplay());
        $this->assertStringContainsString('Updated README.md', $tester->getDisplay());
    }

    public function test_check_passes_once_written(): void
    {
        $this->tester()->execute(['--path' => $this->path, '--workflow' => self::WORKFLOW, '--write' => true]);
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['--path' => $this->path, '--workflow' => self::WORKFLOW, '--check' => true]));
        $this->assertStringNotContainsString('out of date', $tester->getDisplay());
    }

    public function test_write_leaves_up_to_date_files_alone(): void
    {
        $this->tester()->execute(['--path' => $this->path, '--workflow' => self::WORKFLOW, '--write' => true]);
        $tester = $this->tester();

        $tester->execute(['--path' => $this->path, '--workflow' => self::WORKFLOW, '--write' => true]);

        $this->assertStringNotContainsString('Updated', $tester->getDisplay());
    }

    public function test_check_names_each_file_out_of_date_and_writes_nothing(): void
    {
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['--path' => $this->path, '--workflow' => self::WORKFLOW, '--check' => true]));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('src/Symfony/README.md is out of date', $display);
        $this->assertStringContainsString('src/Aws/README.md is out of date', $display);
        $this->assertMatchesRegularExpression('/^README\.md is out of date$/m', $display);
        $this->assertStringContainsString("Run otel packages:badges --path='{$this->path}' --workflow='project-{slug}.yml' --coverage='flag' --write to update them.", $display);
        $this->assertSame("# Package\n\n" . self::markers('package-badges') . "\nUsage\n", $this->read('src/Aws/README.md'));
    }

    public function test_the_suggested_write_keeps_the_coverage_and_workflow_of_the_check(): void
    {
        $this->write('codecov.yml', "component_management:\n  individual_components:\n    - component_id: aws\n      paths:\n        - \"src/Aws/**\"\n");
        $tester = $this->tester();

        $tester->execute(['--path' => $this->path, '--coverage' => 'component', '--check' => true]);

        $this->assertStringContainsString("Run otel packages:badges --path='{$this->path}' --workflow='php.yml' --coverage='component' --write to update them.", $tester->getDisplay());
    }

    public function test_a_package_readme_without_markers_fails_and_nothing_is_written(): void
    {
        $this->write('src/Symfony/README.md', "# Symfony\n");
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['--path' => $this->path, '--workflow' => self::WORKFLOW, '--write' => true]));
        $this->assertStringContainsString(
            'src/Symfony/README.md has no package-badges block. Add <!-- package-badges:start --> and <!-- package-badges:end --> where the badges go',
            $tester->getDisplay(),
        );
        $this->assertSame("# Package\n\n" . self::markers('package-badges') . "\nUsage\n", $this->read('src/Aws/README.md'));
    }

    public function test_a_root_readme_without_markers_fails(): void
    {
        $this->write('README.md', "# Contrib\n");
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['--path' => $this->path, '--workflow' => self::WORKFLOW, '--write' => true]));
        $this->assertStringContainsString('README.md has no package-table block. Add <!-- package-table:start --> and <!-- package-table:end --> where the table goes', $tester->getDisplay());
    }

    public function test_markers_that_are_not_a_pair_fail_naming_the_file(): void
    {
        $this->write('src/Aws/README.md', "<!-- package-badges:start -->\n");
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['--path' => $this->path, '--workflow' => self::WORKFLOW, '--check' => true]));
        $this->assertStringContainsString('src/Aws/README.md: The package-badges block needs its markers', $tester->getDisplay());
    }

    public function test_a_package_without_a_readme_fails(): void
    {
        unlink("{$this->path}/src/Symfony/README.md");
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['--path' => $this->path, '--workflow' => self::WORKFLOW, '--check' => true]));
        $this->assertStringContainsString('src/Symfony/README.md not found', $tester->getDisplay());
    }

    public function test_component_coverage_reports_a_component_of_no_package(): void
    {
        $this->write('codecov.yml', "component_management:\n  individual_components:\n    - component_id: aws\n      paths:\n        - \"src/Aws/**\"\n    - component_id: gone\n      paths:\n        - \"src/Gone/**\"\n");
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['--path' => $this->path, '--coverage' => 'component', '--write' => true]));
        $this->assertStringContainsString('codecov.yml component gone is no package', $tester->getDisplay());
        $this->assertSame("# Package\n\n" . self::markers('package-badges') . "\nUsage\n", $this->read('src/Aws/README.md'));
    }

    public function test_the_ci_badge_shows_php_yml_by_default(): void
    {
        $this->tester()->execute(['--path' => $this->path, '--write' => true]);

        $this->assertStringContainsString('/actions/workflows/php.yml/badge.svg', $this->read('src/Aws/README.md'));
    }

    public function test_write_and_check_cannot_be_used_together(): void
    {
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['--path' => $this->path, '--write' => true, '--check' => true]));
        $this->assertStringContainsString('--write and --check cannot be used together', $tester->getDisplay());
    }

    public function test_an_unknown_coverage_source_fails(): void
    {
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['--path' => $this->path, '--coverage' => 'flags']));
        $this->assertStringContainsString('Unknown coverage source "flags"', $tester->getDisplay());
    }

    public function test_a_path_that_is_not_a_monorepo_fails(): void
    {
        unlink("{$this->path}/.gitsplit.yml");
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['--path' => $this->path]));
        $this->assertStringContainsString('is not a monorepo checkout', $tester->getDisplay());
    }

    private static function markers(string $name, string $content = ''): string
    {
        return "<!-- {$name}:start -->\n" . ($content === '' ? '' : "{$content}\n") . "<!-- {$name}:end -->\n";
    }

    private function tester(): CommandTester
    {
        return new CommandTester(new BadgesCommand());
    }

    private function write(string $file, string $contents): void
    {
        $path = "{$this->path}/{$file}";
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
    }

    private function read(string $file): string
    {
        return (string) file_get_contents("{$this->path}/{$file}");
    }
}
