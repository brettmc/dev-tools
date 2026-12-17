<?php

declare(strict_types=1);

namespace OpenTelemetry\DevTools\Tests\Unit\Package\Badges;

use OpenTelemetry\DevTools\Package\Badges\Badges;
use OpenTelemetry\DevTools\Package\Badges\Package;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OpenTelemetry\DevTools\Package\Badges\Badges
 * @covers \OpenTelemetry\DevTools\Package\Badges\Package
 */
class BadgesTest extends TestCase
{
    private const CONTRIB = 'open-telemetry/opentelemetry-php-contrib';

    public function test_a_package_is_named_by_its_prefix_without_src(): void
    {
        $this->assertSame('Instrumentation/Laravel', (new Package('src/Instrumentation/Laravel', null))->name);
        $this->assertSame('proto/otel', (new Package('proto/otel', null))->name);
    }

    public function test_the_ci_badge_links_the_packages_workflow_on_main(): void
    {
        $badges = new Badges(self::CONTRIB, 'project-{slug}.yml', Badges::FLAG);

        $this->assertSame(
            '[![CI](https://github.com/open-telemetry/opentelemetry-php-contrib/actions/workflows/project-instrumentation-laravel.yml/badge.svg?branch=main)](https://github.com/open-telemetry/opentelemetry-php-contrib/actions/workflows/project-instrumentation-laravel.yml?query=branch%3Amain)',
            $badges->ci(new Package('src/Instrumentation/Laravel', 'Instrumentation/Laravel')),
        );
    }

    public function test_a_workflow_without_a_slug_is_the_same_for_every_package(): void
    {
        $badges = new Badges('open-telemetry/opentelemetry-php', 'php.yml', Badges::COMPONENT);

        $this->assertSame(
            '[![CI](https://github.com/open-telemetry/opentelemetry-php/actions/workflows/php.yml/badge.svg?branch=main)](https://github.com/open-telemetry/opentelemetry-php/actions/workflows/php.yml?query=branch%3Amain)',
            $badges->ci(new Package('src/SDK', 'sdk')),
        );
    }

    public function test_the_coverage_badge_links_the_packages_codecov_flag(): void
    {
        $badges = new Badges(self::CONTRIB, 'project-{slug}.yml', Badges::FLAG);

        $this->assertSame(
            '[![Coverage](https://codecov.io/gh/open-telemetry/opentelemetry-php-contrib/branch/main/graph/badge.svg?flag=Instrumentation%2FLaravel)](https://app.codecov.io/gh/open-telemetry/opentelemetry-php-contrib?flags%5B0%5D=Instrumentation%2FLaravel)',
            $badges->coverage(new Package('src/Instrumentation/Laravel', 'Instrumentation/Laravel')),
        );
    }

    public function test_the_coverage_badge_links_the_packages_codecov_component(): void
    {
        $badges = new Badges('open-telemetry/opentelemetry-php', 'php.yml', Badges::COMPONENT);

        $this->assertSame(
            '[![Coverage](https://codecov.io/gh/open-telemetry/opentelemetry-php/branch/main/graph/badge.svg?component=exporter_otlp)](https://app.codecov.io/gh/open-telemetry/opentelemetry-php/components?components%5B0%5D=exporter_otlp)',
            $badges->coverage(new Package('src/Contrib/Otlp', 'exporter_otlp')),
        );
    }

    public function test_a_package_without_coverage_has_no_coverage_badge(): void
    {
        $badges = new Badges(self::CONTRIB, 'project-{slug}.yml', Badges::FLAG);

        $this->assertNull($badges->coverage(new Package('src/AutoInstrumentationInstaller', null)));
    }

    public function test_a_packages_block_is_its_ci_badge_then_its_coverage_badge(): void
    {
        $badges = new Badges(self::CONTRIB, 'project-{slug}.yml', Badges::FLAG);
        $aws = new Package('src/Aws', 'Aws');
        $installer = new Package('src/AutoInstrumentationInstaller', null);

        $this->assertSame($badges->ci($aws) . "\n" . $badges->coverage($aws), $badges->block($aws));
        $this->assertSame($badges->ci($installer), $badges->block($installer));
    }

    public function test_the_table_lists_each_package_with_its_badges_sorted_by_name(): void
    {
        $badges = new Badges(self::CONTRIB, 'project-{slug}.yml', Badges::FLAG);
        $symfony = new Package('src/Symfony', 'Symfony');
        $aws = new Package('src/Aws', 'Aws');
        $installer = new Package('src/AutoInstrumentationInstaller', null);

        $this->assertSame(
            implode("\n", [
                '| Package | CI | Coverage |',
                '|---|---|---|',
                sprintf('| [AutoInstrumentationInstaller](src/AutoInstrumentationInstaller) | %s |  |', $badges->ci($installer)),
                sprintf('| [Aws](src/Aws) | %s | %s |', $badges->ci($aws), $badges->coverage($aws)),
                sprintf('| [Symfony](src/Symfony) | %s | %s |', $badges->ci($symfony), $badges->coverage($symfony)),
            ]),
            $badges->table([$symfony, $aws, $installer]),
        );
    }

    public function test_an_unknown_coverage_source_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown coverage source "flags": use flag or component');

        new Badges(self::CONTRIB, 'project-{slug}.yml', 'flags');
    }
}
