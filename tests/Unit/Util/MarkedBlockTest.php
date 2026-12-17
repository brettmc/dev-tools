<?php

declare(strict_types=1);

namespace OpenTelemetry\DevTools\Tests\Unit\Util;

use OpenTelemetry\DevTools\Util\MarkedBlock;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @covers \OpenTelemetry\DevTools\Util\MarkedBlock
 */
class MarkedBlockTest extends TestCase
{
    public function test_it_replaces_what_is_between_the_markers(): void
    {
        $this->assertSame(
            "# Aws\n<!-- badges:start -->\nnew\n<!-- badges:end -->\nText\n",
            MarkedBlock::replace("# Aws\n<!-- badges:start -->\nold\nolder\n<!-- badges:end -->\nText\n", 'badges', 'new'),
        );
    }

    public function test_it_keeps_the_line_endings_of_the_text(): void
    {
        $this->assertSame(
            "<!-- badges:start -->\r\none\r\ntwo\r\n<!-- badges:end -->\r\n",
            MarkedBlock::replace("<!-- badges:start -->\r\n<!-- badges:end -->\r\n", 'badges', "one\ntwo"),
        );
    }

    public function test_it_is_null_when_the_text_has_no_markers(): void
    {
        $this->assertNull(MarkedBlock::replace("# Aws\n", 'badges', 'new'));
    }

    /**
     * @dataProvider unpaired
     */
    public function test_it_fails_on_markers_that_are_not_a_pair(string $text): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The badges block needs its markers <!-- badges:start --> and <!-- badges:end --> exactly once, in that order');

        MarkedBlock::replace($text, 'badges', 'new');
    }

    public static function unpaired(): array
    {
        return [
            'no end' => ["<!-- badges:start -->\n"],
            'no start' => ["<!-- badges:end -->\n"],
            'reversed' => ["<!-- badges:end -->\n<!-- badges:start -->\n"],
            'twice' => ["<!-- badges:start -->\n<!-- badges:end -->\n<!-- badges:start -->\n<!-- badges:end -->\n"],
        ];
    }
}
