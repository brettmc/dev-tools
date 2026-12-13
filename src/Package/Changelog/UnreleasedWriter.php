<?php

declare(strict_types=1);

namespace OpenTelemetry\DevTools\Package\Changelog;

/**
 * Writes the entries of changelog fragments under `## Unreleased`, each linked to the pull request
 * that added it, and leaves the rest of the file byte for byte as it was.
 */
final class UnreleasedWriter
{
    private const PULL_REQUEST = 'https://github.com/%s/pull/%d';

    /**
     * Entries go after those already in their section. A section Unreleased lacks is added in
     * ChangelogSection order. A pull request link goes before an entry's final full stop, and its
     * definition among the others, in numeric order. When the numbered definitions are not in
     * order already, it goes after the last of them.
     *
     * @param list<array{0: Fragment, 1: ?int}> $fragments each fragment and the pull request that
     *        added it, in the order their entries are written
     * @param string $repository the `org/project` the pull requests belong to
     * @throws ChangelogException when there is no Unreleased section
     */
    public function add(string $markdown, array $fragments, string $repository): string
    {
        $parts = preg_split('/(\r\n|\n|\r)/', $markdown, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        /** @var list<array{0: string, 1: string}> $lines each line and its line ending */
        $lines = [];
        for ($i = 0; $i < count($parts); $i += 2) {
            $lines[] = [$parts[$i], $parts[$i + 1] ?? ''];
        }
        if (count($lines) > 1 && $lines[array_key_last($lines)] === ['', '']) {
            array_pop($lines);
        }
        $eol = array_values(array_filter(array_column($lines, 1)))[0] ?? "\n";

        [$bullets, $references] = self::bullets($fragments, $repository, new ChangelogLinks($markdown));
        [$start, $end, $definitions] = self::find($lines);
        [$before, $after] = self::insertions($lines, $start, $end, array_column($definitions, 0), $bullets);
        $tail = [];
        $numbered = [];
        foreach ($definitions as [$index, $label]) {
            preg_match('/^#(\d+)$/', $label, $m) === 1 && $numbered[] = [(int) $m[1], $index];
        }
        $sorted = $numbers = array_column($numbered, 0);
        sort($sorted);
        $ascending = $numbers === $sorted;
        $defined = array_map(static fn (array $d): string => strtolower($d[1]), $definitions);
        foreach ($references as $number => $url) {
            if (in_array("#{$number}", $defined, true)) {
                continue;
            }
            $definition = "[#{$number}]: {$url}";
            $next = $ascending ? (array_values(array_filter($numbered, static fn (array $n): bool => $n[0] > $number))[0][1] ?? null) : null;
            if ($next !== null) {
                $before[$next][] = $definition;
            } elseif ($definitions !== []) {
                $at = $numbered === [] ? $definitions[array_key_last($definitions)][0] : $numbered[array_key_last($numbered)][1];
                $after[$at][] = $definition;
            } else {
                $tail[] = $definition;
            }
        }

        $keep = count($lines) - 1;
        if ($tail !== []) {
            while ($keep > 0 && trim($lines[$keep][0]) === '') {
                $keep--;
            }
        }
        $out = [];
        foreach (array_slice($lines, 0, $keep + 1) as $index => $line) {
            foreach ($before[$index] ?? [] as $text) {
                $out[] = [$text, $eol];
            }
            $out[] = $line;
            foreach ($after[$index] ?? [] as $text) {
                $out[] = [$text, $eol];
            }
        }
        if ($tail !== []) {
            $out[] = ['', $eol];
            foreach ($tail as $text) {
                $out[] = [$text, $eol];
            }
        }

        $result = '';
        foreach ($out as $index => [$text, $ending]) {
            $result .= $text . ($ending === '' && $index < count($out) - 1 ? $eol : $ending);
        }

        return $result;
    }

    /**
     * @param list<array{0: Fragment, 1: ?int}> $fragments
     * A `[#12]` that $existing already defines as another URL, such as a pull request of another
     * repository, keeps that meaning, so the link to pull request 12 is written inline instead.
     *
     * @return array{0: array<string, list<string>>, 1: array<int, string>} the lines to write by
     *         ChangelogSection value, and the URL of each pull request they reference, by number
     */
    private static function bullets(array $fragments, string $repository, ChangelogLinks $existing): array
    {
        $bullets = [];
        $references = [];
        foreach ($fragments as [$fragment, $number]) {
            foreach ($fragment->bullets as $section => $list) {
                foreach ($list as $bullet) {
                    if ($number !== null) {
                        $url = sprintf(self::PULL_REQUEST, $repository, $number);
                        $taken = ($existing->url("#{$number}") ?? $url) !== $url;
                        $links = $taken ? $existing : new ChangelogLinks("[#{$number}]: {$url}");
                        if (!$links->linksTo($bullet, $url)) {
                            $bullet = self::link($bullet, $number, $taken ? $url : null);
                        }
                        if (!$taken && in_array("#{$number}", $links->references($bullet), true)) {
                            $references[$number] = $url;
                        }
                    }
                    $bullets[$section] = [...$bullets[$section] ?? [], ...explode("\n", $bullet)];
                }
            }
        }
        ksort($references);

        return [$bullets, $references];
    }

    /**
     * $bullet with a link to pull request $number before the full stop of its last line outside a
     * code block, or at the end of that line when it has none. The link is a reference, or inline
     * to $url when one is given.
     */
    private static function link(string $bullet, int $number, ?string $url = null): string
    {
        $link = $url === null ? "[#{$number}]" : "[#{$number}]({$url})";
        $lines = explode("\n", $bullet);
        $fences = new CodeFences();
        $last = 0;
        foreach ($lines as $index => $line) {
            if (!$fences->read($line, $index + 1)) {
                $last = $index;
            }
        }
        $line = rtrim($lines[$last]);
        $lines[$last] = str_ends_with($line, '.')
            ? substr($line, 0, -1) . " ({$link})."
            : "{$line} ({$link})";

        return implode("\n", $lines);
    }

    /**
     * @param list<array{0: string, 1: string}> $lines
     * @throws ChangelogException when there is no Unreleased section
     * @return array{0: int, 1: int, 2: list<array{0: int, 1: string}>} the index of the Unreleased
     *         heading, of the line that ends its section, and each link definition's index and label.
     *         When Unreleased is the last release, the definitions after it end it.
     */
    private static function find(array $lines): array
    {
        $fences = new CodeFences();
        $start = null;
        $end = null;
        $definitions = [];
        foreach ($lines as $index => [$line]) {
            if ($fences->read($line, $index + 1)) {
                continue;
            }
            if (preg_match(ChangelogReleases::DEFINITION, $line, $m) === 1) {
                $definitions[] = [$index, $m[1]];
            } elseif (preg_match('/^## (.+?)\s*$/', $line, $m) === 1) {
                if ($start !== null) {
                    $end ??= $index;
                } elseif (strcasecmp($m[1], 'Unreleased') === 0) {
                    $start = $index;
                }
            }
        }
        if ($start === null) {
            throw new ChangelogException('No "## Unreleased" section found');
        }
        if ($end === null) {
            $defined = array_flip(array_column($definitions, 0));
            $end = count($lines);
            foreach (array_reverse(array_keys($lines)) as $index) {
                if ($index <= $start || (!isset($defined[$index]) && trim($lines[$index][0]) !== '')) {
                    break;
                }
                $end = $index;
            }
        }

        return [$start, $end, $definitions];
    }

    /**
     * @param list<array{0: string, 1: string}> $lines
     * @param list<int> $definitions the index of each link definition, which belongs to no section
     * @param array<string, list<string>> $bullets
     * @return array{0: array<int, list<string>>, 1: array<int, list<string>>} the lines to write
     *         before and after each line, by its index
     */
    private static function insertions(array $lines, int $start, int $end, array $definitions, array $bullets): array
    {
        $definitions = array_flip($definitions);
        $fences = new CodeFences();
        $last = $start;
        /** @var array<string, array{heading: int, last: int}> $sections */
        $sections = [];
        $section = null;
        for ($index = $start + 1; $index < $end; $index++) {
            $line = $lines[$index][0];
            $fenced = $fences->read($line, $index + 1);
            if (isset($definitions[$index])) {
                continue;
            }
            if (!$fenced && preg_match('/^### (.+?)\s*$/', $line, $m) === 1 && ($heading = ChangelogSection::tryFrom($m[1])) !== null) {
                $section = isset($sections[$heading->value]) ? null : $heading->value;
                $section !== null && $sections[$section] = ['heading' => $index, 'last' => $index];
            } elseif (trim($line) !== '' && $section !== null) {
                $sections[$section]['last'] = $index;
            }
            trim($line) !== '' && $last = $index;
        }

        $before = [];
        $after = [];
        $order = array_flip(array_map(static fn (ChangelogSection $s): string => $s->value, ChangelogSection::cases()));
        foreach (array_keys($order) as $value) {
            $new = $bullets[$value] ?? [];
            if ($new === []) {
                continue;
            }
            if (isset($sections[$value])) {
                ['heading' => $heading, 'last' => $at] = $sections[$value];
                $after[$at] = [...$after[$at] ?? [], ...($at === $heading ? [''] : []), ...$new];

                continue;
            }
            $later = array_filter($sections, static fn (array $s, string $v): bool => $order[$v] > $order[$value], ARRAY_FILTER_USE_BOTH);
            if ($later !== []) {
                $at = min(array_column($later, 'heading'));
                $before[$at] = [...$before[$at] ?? [], "### {$value}", '', ...$new, ''];
            } else {
                $after[$last] = [...$after[$last] ?? [], '', "### {$value}", '', ...$new];
            }
        }
        foreach (array_keys($after) as $index) {
            if (isset($lines[$index + 1]) && trim($lines[$index + 1][0]) !== '') {
                $after[$index][] = '';
            }
        }

        return [$before, $after];
    }
}
