<?php

declare(strict_types=1);

namespace OpenTelemetry\DevTools\Tests\Unit\Package\Badges;

use OpenTelemetry\DevTools\Package\Badges\Badges;
use OpenTelemetry\DevTools\Package\Badges\Package;
use OpenTelemetry\DevTools\Package\Badges\Packages;
use OpenTelemetry\DevTools\Tests\Unit\Behavior\UsesVfsTrait;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @covers \OpenTelemetry\DevTools\Package\Badges\Packages
 */
class PackagesTest extends TestCase
{
    use UsesVfsTrait;

    #[\Override]
    public function setUp(): void
    {
        $this->setUpVcs();
    }

    public function test_the_repository_is_read_from_the_project_url(): void
    {
        $this->splits('src/Aws');

        $this->assertSame('open-telemetry/opentelemetry-php-contrib', Packages::read($this->root->url(), Badges::FLAG)->repository);
    }

    public function test_a_checkout_without_a_project_url_is_refused(): void
    {
        $this->splits('src/Aws');
        file_put_contents($this->root->url() . '/.gitsplit.yml', "splits:\n  - prefix: \"src/Aws\"\n    target: \"https://github.com/opentelemetry-php/aws.git\"\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('.gitsplit.yml has no project_url, so the badges have no repository to link to');

        Packages::read($this->root->url(), Badges::FLAG);
    }

    public function test_flag_coverage_is_measured_for_a_package_with_a_phpunit_config(): void
    {
        $this->splits('src/Aws', 'src/AutoInstrumentationInstaller', 'src/Instrumentation/PDO');
        $this->write('src/Aws/phpunit.xml.dist', '');
        $this->write('src/Instrumentation/PDO/phpunit.xml.dist', '');

        $this->assertEquals(
            [new Package('src/Aws', 'Aws'), new Package('src/AutoInstrumentationInstaller', null), new Package('src/Instrumentation/PDO', 'Instrumentation/PDO')],
            Packages::read($this->root->url(), Badges::FLAG)->list,
        );
    }

    public function test_a_package_that_skips_ci_is_left_out(): void
    {
        $this->splits('src/Aws', 'src/OperatorPackages/autoinstrumentation-php');
        $this->write('src/OperatorPackages/autoinstrumentation-php/composer.json', '{"extra": {"ci": {"skip": true}}}');

        $this->assertEquals([new Package('src/Aws', null)], Packages::read($this->root->url(), Badges::FLAG)->list);
    }

    public function test_a_split_without_a_composer_json_is_left_out(): void
    {
        $this->splits('src/Aws', 'src/Gone');
        unlink($this->root->url() . '/src/Gone/composer.json');

        $this->assertEquals([new Package('src/Aws', null)], Packages::read($this->root->url(), Badges::FLAG)->list);
    }

    public function test_a_composer_json_that_does_not_parse_is_refused_naming_it(): void
    {
        $this->splits('src/Aws');
        $this->write('src/Aws/composer.json', '{');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('src/Aws/composer.json does not parse: Syntax error');

        Packages::read($this->root->url(), Badges::FLAG);
    }

    public function test_component_coverage_is_measured_for_a_package_with_a_component(): void
    {
        $this->splits('src/SDK', 'src/SemConv', 'src/Contrib/Otlp');
        $this->codecov([['sdk', ['src/SDK/**']], ['exporter_otlp', ['src/Contrib/Otlp/**']]]);

        $this->assertEquals(
            [new Package('src/SDK', 'sdk'), new Package('src/SemConv', null), new Package('src/Contrib/Otlp', 'exporter_otlp')],
            Packages::read($this->root->url(), Badges::COMPONENT)->list,
        );
        $this->assertSame([], Packages::read($this->root->url(), Badges::COMPONENT)->problems);
    }

    public function test_a_component_needs_the_packages_whole_prefix(): void
    {
        $this->splits('src/SDK', 'src/Config/SDK');
        $this->codecov([['config', ['src/Config/SDK/**']]]);

        $this->assertEquals(
            [new Package('src/SDK', null), new Package('src/Config/SDK', 'config')],
            Packages::read($this->root->url(), Badges::COMPONENT)->list,
        );
    }

    public function test_a_component_of_no_package_is_a_problem(): void
    {
        $this->splits('src/SDK');
        $this->codecov([['sdk', ['src/SDK/**']], ['gone', ['src/Gone/**']]]);

        $this->assertSame(
            ['codecov.yml component gone is no package: none of its paths is a package prefix followed by /**'],
            Packages::read($this->root->url(), Badges::COMPONENT)->problems,
        );
    }

    public function test_two_components_of_one_package_are_a_problem(): void
    {
        $this->splits('src/SDK');
        $this->codecov([['sdk', ['src/SDK/**']], ['sdk_again', ['src/SDK/**']]]);

        $this->assertSame(
            ['codecov.yml components sdk and sdk_again both have src/SDK/**, so its coverage badge could show either'],
            Packages::read($this->root->url(), Badges::COMPONENT)->problems,
        );
    }

    public function test_component_coverage_needs_a_codecov_yml(): void
    {
        $this->splits('src/SDK');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('codecov.yml not found: component coverage reads its component_management');

        Packages::read($this->root->url(), Badges::COMPONENT);
    }

    public function test_flag_coverage_ignores_codecov_components(): void
    {
        $this->splits('src/SDK');
        $this->codecov([['sdk', ['src/SDK/**']]]);

        $this->assertEquals([new Package('src/SDK', null)], Packages::read($this->root->url(), Badges::FLAG)->list);
    }

    private function splits(string ...$prefixes): void
    {
        $yaml = "project_url: \"https://github.com/open-telemetry/opentelemetry-php-contrib.git\"\nsplits:\n";
        foreach ($prefixes as $prefix) {
            $yaml .= "  - prefix: \"{$prefix}\"\n    target: \"https://github.com/opentelemetry-php/" . strtolower(basename($prefix)) . ".git\"\n";
            $this->write("{$prefix}/composer.json", '{}');
        }
        $this->write('.gitsplit.yml', $yaml);
    }

    /**
     * @param list<array{string, list<string>}> $components
     */
    private function codecov(array $components): void
    {
        $yaml = "component_management:\n  individual_components:\n";
        foreach ($components as [$id, $paths]) {
            $yaml .= "    - component_id: {$id}\n      paths:\n";
            foreach ($paths as $path) {
                $yaml .= "        - \"{$path}\"\n";
            }
        }
        $this->write('codecov.yml', $yaml);
    }

    private function write(string $file, string $contents): void
    {
        $path = $this->root->url() . '/' . $file;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
    }
}
