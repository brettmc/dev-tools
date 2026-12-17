<?php

declare(strict_types=1);

namespace OpenTelemetry\DevTools\Util;

use RuntimeException;

/**
 * Generated text kept in a file between a pair of markers:
 *
 *     <!-- name:start -->
 *     <!-- name:end -->
 */
final class MarkedBlock
{
    /**
     * $text with the named block's content replaced, or null when $text has neither of its markers.
     *
     * @throws RuntimeException when the markers are missing one of the pair, repeated or out of order
     */
    public static function replace(string $text, string $name, string $content): ?string
    {
        $start = "<!-- {$name}:start -->";
        $end = "<!-- {$name}:end -->";
        //keep the line endings of the file
        $eol = str_contains($text, "\r\n") ? "\r\n" : "\n";
        $content = str_replace("\n", $eol, $content);
        $starts = substr_count($text, $start);
        $ends = substr_count($text, $end);
        if ($starts === 0 && $ends === 0) {
            return null;
        }
        if ($starts !== 1 || $ends !== 1 || strpos($text, $start) > strpos($text, $end)) {
            throw new RuntimeException("The {$name} block needs its markers {$start} and {$end} exactly once, in that order");
        }
        $replaced = preg_replace_callback(
            '/' . preg_quote($start, '/') . '.*?' . preg_quote($end, '/') . '/s',
            static fn (): string => "{$start}{$eol}{$content}{$eol}{$end}",
            $text,
        );
        if ($replaced === null) {
            throw new RuntimeException("Could not replace the {$name} block: " . preg_last_error_msg());
        }

        return $replaced;
    }
}
