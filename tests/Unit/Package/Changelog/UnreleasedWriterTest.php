<?php

declare(strict_types=1);

namespace OpenTelemetry\DevTools\Tests\Unit\Package\Changelog;

use OpenTelemetry\DevTools\Package\Changelog\ChangelogException;
use OpenTelemetry\DevTools\Package\Changelog\ChangelogParser;
use OpenTelemetry\DevTools\Package\Changelog\UnreleasedWriter;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OpenTelemetry\DevTools\Package\Changelog\UnreleasedWriter
 * @covers \OpenTelemetry\DevTools\Package\Changelog\ChangelogParser
 * @covers \OpenTelemetry\DevTools\Package\Changelog\ChangelogLinks
 * @covers \OpenTelemetry\DevTools\Package\Changelog\ChangelogException
 * @covers \OpenTelemetry\DevTools\Package\Changelog\CodeFences
 * @covers \OpenTelemetry\DevTools\Package\Changelog\Fragment
 * @covers \OpenTelemetry\DevTools\Package\Changelog\UnreleasedChanges
 * @covers \OpenTelemetry\DevTools\Package\Changelog\MarkdownText
 */
class UnreleasedWriterTest extends TestCase
{
    private const REPOSITORY = 'open-telemetry/opentelemetry-php';
    private const RELEASED = "## 1.0.0 - 2026-12-01\n\n### Fixed\n\n- An old fix ([#1]).\n\n";
    private const DEFINITION_1 = "[#1]: https://github.com/open-telemetry/opentelemetry-php/pull/1\n";

    private UnreleasedWriter $writer;

    #[\Override]
    public function setUp(): void
    {
        $this->writer = new UnreleasedWriter();
    }

    public function test_entries_go_after_those_already_in_their_section(): void
    {
        $result = $this->add(
            "## Unreleased\n\n### Fixed\n\n- A bug ([#1]).\n\n" . self::RELEASED . self::DEFINITION_1,
            [["### Fixed\n\n- Another bug.\n", 12]],
        );

        $this->assertSame(
            "## Unreleased\n\n### Fixed\n\n- A bug ([#1]).\n- Another bug ([#12]).\n\n" . self::RELEASED . self::DEFINITION_1 . $this->definition(12),
            $result,
        );
    }

    public function test_entries_of_several_fragments_keep_the_order_given(): void
    {
        $result = $this->add(
            "## Unreleased\n\n" . self::RELEASED,
            [["### Fixed\n\n- B.\n", 20], ["### Fixed\n\n- A.\n", 10]],
        );

        $this->assertSame("## Unreleased\n\n### Fixed\n\n- B ([#20]).\n- A ([#10]).\n\n" . self::RELEASED . $this->definition(10) . $this->definition(20), $result);
    }

    public function test_a_missing_section_is_added_in_section_order(): void
    {
        $result = $this->add(
            "## Unreleased\n\n### Breaking changes\n\n- Dropped X.\n\n### Fixed\n\n- A bug.\n\n" . self::RELEASED,
            [["### Fixed\n\n- Another bug.\n\n### Added\n\n- A thing.\n", null]],
        );

        $this->assertSame(
            "## Unreleased\n\n### Breaking changes\n\n- Dropped X.\n\n### Added\n\n- A thing.\n\n### Fixed\n\n- A bug.\n- Another bug.\n\n" . self::RELEASED,
            $result,
        );
    }

    public function test_a_section_later_than_all_others_goes_last_in_unreleased(): void
    {
        $result = $this->add("## Unreleased\n\n### Added\n\n- A thing.\n\n" . self::RELEASED, [["### Security\n\n- A hole.\n", null]]);

        $this->assertSame("## Unreleased\n\n### Added\n\n- A thing.\n\n### Security\n\n- A hole.\n\n" . self::RELEASED, $result);
    }

    public function test_entries_fill_an_empty_unreleased(): void
    {
        $result = $this->add("## Unreleased\n\n" . self::RELEASED, [["### Fixed\n\n- A bug.\n", null]]);

        $this->assertSame("## Unreleased\n\n### Fixed\n\n- A bug.\n\n" . self::RELEASED, $result);
    }

    public function test_entries_fill_a_section_heading_with_none(): void
    {
        $result = $this->add("## Unreleased\n\n### Fixed\n\n" . self::RELEASED, [["### Fixed\n\n- A bug.\n", null]]);

        $this->assertSame("## Unreleased\n\n### Fixed\n\n- A bug.\n\n" . self::RELEASED, $result);
    }

    public function test_entries_go_before_the_definitions_when_unreleased_is_last(): void
    {
        $result = $this->add("## Unreleased\n\n### Fixed\n\n- A bug ([#1]).\n\n" . self::DEFINITION_1, [["### Fixed\n\n- Another.\n", 12]]);

        $this->assertSame("## Unreleased\n\n### Fixed\n\n- A bug ([#1]).\n- Another ([#12]).\n\n" . self::DEFINITION_1 . $this->definition(12), $result);
    }

    public function test_a_definition_inside_unreleased_does_not_end_it(): void
    {
        $unreleased = "## Unreleased\n\n### Added\n\n- X ([#1]).\n\n" . self::DEFINITION_1 . "\n### Fixed\n\n- Y.\n";

        $this->assertSame(
            str_replace('- Y.', "- Y.\n- Z.", $unreleased) . "\n" . self::RELEASED,
            $this->add($unreleased . "\n" . self::RELEASED, [["### Fixed\n\n- Z.\n", null]]),
        );
        $this->assertSame(
            "## Unreleased\n\n### Fixed\n\n- Y ([#1]).\n- Z.\n\n" . self::DEFINITION_1 . "\n" . self::RELEASED,
            $this->add("## Unreleased\n\n### Fixed\n\n- Y ([#1]).\n" . self::DEFINITION_1 . "\n" . self::RELEASED, [["### Fixed\n\n- Z.\n", null]]),
        );
    }

    public function test_entries_go_at_the_end_when_unreleased_ends_the_file(): void
    {
        $this->assertSame("## Unreleased\n\n### Fixed\n\n- A bug.\n", $this->add('## Unreleased', [["### Fixed\n\n- A bug.\n", null]]));
        $this->assertSame("## Unreleased\n\n### Fixed\n\n- A.\n- B.\n", $this->add("## Unreleased\n\n### Fixed\n\n- A.", [["### Fixed\n\n- B.\n", null]]));
    }

    public function test_a_blank_line_separates_new_entries_from_a_heading_after_them(): void
    {
        $this->assertSame(
            "## Unreleased\n\n### Fixed\n\n- A.\n\n## 1.0.0 - 2026-12-01\n",
            $this->add("## Unreleased\n## 1.0.0 - 2026-12-01\n", [["### Fixed\n\n- A.\n", null]]),
        );
        $this->assertSame(
            "## Unreleased\n\n### Added\n\n- A.\n- B.\n\n### Fixed\n",
            $this->add("## Unreleased\n\n### Added\n\n- A.\n### Fixed\n", [["### Added\n\n- B.\n", null]]),
        );
    }

    /**
     * @dataProvider links
     */
    public function test_the_link_goes_before_the_final_full_stop(string $bullet, string $expected): void
    {
        $result = $this->add("## Unreleased\n\n" . self::RELEASED, [["### Fixed\n\n{$bullet}\n", 12]]);

        $this->assertStringStartsWith("## Unreleased\n\n### Fixed\n\n{$expected}\n\n## 1.0.0", $result);
    }

    public static function links(): iterable
    {
        yield 'full stop' => ['- A bug.', '- A bug ([#12]).'];
        yield 'no full stop' => ['- A bug', '- A bug ([#12])'];
        yield 'trailing space' => ['- A bug. ', '- A bug ([#12]).'];
        yield 'wrapped' => ["- A bug,\n  wrapped.", "- A bug,\n  wrapped ([#12])."];
        yield 'code block last' => ["- A bug, as in:\n  ```php\n  f();\n  ```", "- A bug, as in: ([#12])\n  ```php\n  f();\n  ```"];
        yield 'nested bullet last' => ["- Bugs:\n  - one.", "- Bugs:\n  - one ([#12])."];
        yield 'already linked by reference' => ['- A bug ([#12]).', '- A bug ([#12]).'];
        yield 'already linked inline' => ['- A bug ([#12](https://github.com/open-telemetry/opentelemetry-php/pull/12)).', '- A bug ([#12](https://github.com/open-telemetry/opentelemetry-php/pull/12)).'];
        yield 'linked to another pull request' => ['- A bug, as in [#9](https://github.com/open-telemetry/opentelemetry-php/pull/9).', '- A bug, as in [#9](https://github.com/open-telemetry/opentelemetry-php/pull/9) ([#12]).'];
    }

    public function test_a_full_or_collapsed_reference_gets_its_definition(): void
    {
        $result = $this->add("## Unreleased\n\n" . self::RELEASED, [["### Fixed\n\n- A bug ([#12][]).\n- Another, in [the PR][#12].\n", 12]]);

        $this->assertSame("## Unreleased\n\n### Fixed\n\n- A bug ([#12][]).\n- Another, in [the PR][#12].\n\n" . self::RELEASED . $this->definition(12), $result);
    }

    public function test_a_number_defined_for_another_repository_gets_an_inline_link(): void
    {
        $contrib = "[#14]: https://github.com/open-telemetry/opentelemetry-php-contrib/pull/14\n";

        $result = $this->add("## Unreleased\n\n" . self::RELEASED . $contrib, [["### Fixed\n\n- A bug.\n- Another ([#14]).\n", 14]]);

        $this->assertSame(
            "## Unreleased\n\n### Fixed\n\n- A bug ([#14](https://github.com/open-telemetry/opentelemetry-php/pull/14)).\n"
            . "- Another ([#14]) ([#14](https://github.com/open-telemetry/opentelemetry-php/pull/14)).\n\n" . self::RELEASED . $contrib,
            $result,
        );
    }

    public function test_no_link_without_a_pull_request(): void
    {
        $result = $this->add("## Unreleased\n\n" . self::RELEASED . self::DEFINITION_1, [["### Fixed\n\n- A bug.\n", null]]);

        $this->assertSame("## Unreleased\n\n### Fixed\n\n- A bug.\n\n" . self::RELEASED . self::DEFINITION_1, $result);
    }

    public function test_definitions_go_in_numeric_order(): void
    {
        $definitions = $this->definition(5) . $this->definition(10) . $this->definition(200) . "[spec]: https://example.com\n";

        $result = $this->add("## Unreleased\n\n" . self::RELEASED . $definitions, [["### Fixed\n\n- A.\n", 12], ["### Fixed\n\n- B.\n", 7], ["### Fixed\n\n- C.\n", 300]]);

        $this->assertStringEndsWith(
            "\n" . $this->definition(5) . $this->definition(7) . $this->definition(10) . $this->definition(12) . $this->definition(200) . $this->definition(300) . "[spec]: https://example.com\n",
            $result,
        );
    }

    public function test_definitions_out_of_order_get_new_ones_after_the_last(): void
    {
        $definitions = $this->definition(200) . $this->definition(10) . $this->definition(5);

        $result = $this->add("## Unreleased\n\n" . self::RELEASED . $definitions, [["### Fixed\n\n- A.\n", 12]]);

        $this->assertStringEndsWith("\n" . $definitions . $this->definition(12), $result);
    }

    public function test_an_existing_definition_is_kept_and_not_repeated(): void
    {
        $result = $this->add("## Unreleased\n\n" . self::RELEASED . self::DEFINITION_1, [["### Fixed\n\n- A.\n", 1], ["### Fixed\n\n- B.\n", 1]]);

        $this->assertSame("## Unreleased\n\n### Fixed\n\n- A ([#1]).\n- B ([#1]).\n\n" . self::RELEASED . self::DEFINITION_1, $result);
    }

    public function test_the_first_definitions_follow_one_blank_line(): void
    {
        $this->assertSame(
            "## Unreleased\n\n### Fixed\n\n- A ([#12]).\n\n## 1.0.0 - 2026-12-01\n\nSee releases.\n\n" . $this->definition(12),
            $this->add("## Unreleased\n\n## 1.0.0 - 2026-12-01\n\nSee releases.", [["### Fixed\n\n- A.\n", 12]]),
        );
        $this->assertSame(
            "## Unreleased\n\n### Fixed\n\n- A ([#12]).\n\n## 1.0.0 - 2026-12-01\n\nSee releases.\n\n" . $this->definition(12),
            $this->add("## Unreleased\n\n## 1.0.0 - 2026-12-01\n\nSee releases.\n\n\n", [["### Fixed\n\n- A.\n", 12]]),
        );
    }

    public function test_crlf_line_endings_are_kept(): void
    {
        $original = "## Unreleased\r\n\r\n### Fixed\r\n\r\n- A bug.\r\n\r\n" . str_replace("\n", "\r\n", self::RELEASED . self::DEFINITION_1);

        $result = $this->add($original, [["### Fixed\n\n- Another,\n  wrapped.\n\n### Added\n\n- A thing.\n", 12]]);

        $this->assertSame(
            "## Unreleased\r\n\r\n### Added\r\n\r\n- A thing ([#12]).\r\n\r\n### Fixed\r\n\r\n- A bug.\r\n- Another,\r\n  wrapped ([#12]).\r\n\r\n"
            . str_replace("\n", "\r\n", self::RELEASED . self::DEFINITION_1 . $this->definition(12)),
            $result,
        );
    }

    public function test_everything_outside_unreleased_is_kept(): void
    {
        $original = "# Changelog\n\nSome words.\n\n## Unreleased\n\n### Fixed\n\n- Run:\n  ```\n  ## Not a release\n  ### Added\n  ```\n\n" . self::RELEASED . "## 0.9.0 - 2026-01-01\n\n- Odd.\n";

        $result = $this->add($original, [["### Fixed\n\n- A.\n", null]]);

        $this->assertSame(str_replace("  ```\n\n## 1.0.0", "  ```\n- A.\n\n## 1.0.0", $original), $result);
    }

    public function test_no_unreleased_section_is_an_error(): void
    {
        $this->expectException(ChangelogException::class);
        $this->expectExceptionMessage('No "## Unreleased" section found');

        $this->add("# Changelog\n\n## 1.0.0 - 2026-01-01\n", [["### Fixed\n\n- A.\n", null]]);
    }

    /**
     * @param list<array{0: string, 1: ?int}> $fragments the text of each fragment, and its pull request
     */
    private function add(string $markdown, array $fragments): string
    {
        $parser = new ChangelogParser();

        return $this->writer->add(
            $markdown,
            array_map(static fn (array $f): array => [$parser->parseFragment($f[0]), $f[1]], $fragments),
            self::REPOSITORY,
        );
    }

    private function definition(int $number): string
    {
        return "[#{$number}]: https://github.com/open-telemetry/opentelemetry-php/pull/{$number}\n";
    }
}
