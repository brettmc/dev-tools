<?php

declare(strict_types=1);

namespace OpenTelemetry\DevTools\Package\Changelog;

/**
 * Reads the entries under `## Unreleased` in a Keep a Changelog style file, or those of a fragment.
 *
 * Anything under Unreleased that would not survive into the release notes is an error rather than
 * being dropped: a line that is not a heading, a `- ` entry, the continuation of one, or a link
 * definition.
 */
final class ChangelogParser
{
    /**
     * @throws ChangelogException when there is no Unreleased section, or something under it is not an entry
     */
    public function parseUnreleased(string $markdown): UnreleasedChanges
    {
        return $this->parse($markdown, false)->changes;
    }

    /**
     * A fragment is the body of an Unreleased section, held more strictly: each section once and
     * with an entry, and no link definitions, which belong at the foot of CHANGELOG.md.
     *
     * @throws ChangelogException when something in it is not an entry, or it has none
     */
    public function parseFragment(string $markdown): Fragment
    {
        return $this->parse($markdown, true);
    }

    private function parse(string $markdown, bool $fragment): Fragment
    {
        /** @var array<string, list<string>> $entries */
        $entries = [];
        /** @var array<string, list<string>> $bullets */
        $bullets = [];
        $inUnreleased = $fragment;
        $foundUnreleased = $fragment;
        $section = null;
        $sectionLine = 0;
        $current = null;
        $afterFence = false;
        $fences = new CodeFences();

        foreach (preg_split('/\R/', $markdown) ?: [] as $index => $line) {
            $number = $index + 1;
            if ($fences->read($line, $number)) {
                if ($inUnreleased && $section !== null && $current !== null) {
                    $entries[$section->value][$current] .= "\n" . $fences->unindent($line);
                    $bullets[$section->value][$current] .= "\n" . $line;
                } elseif ($inUnreleased) {
                    throw new ChangelogException('a code block must be part of a "- " entry', $number);
                }
                $afterFence = true;

                continue;
            }
            //a closing fence must stay alone on its line to close the block
            $joiner = $afterFence ? "\n" : ' ';
            $afterFence = false;
            if (preg_match('/^## (.+?)\s*$/', $line, $m) === 1) {
                if ($fragment) {
                    throw new ChangelogException('a fragment has no "## " headings, only "### " sections', $number);
                }
                $inUnreleased = strcasecmp($m[1], 'Unreleased') === 0;
                if ($inUnreleased && $foundUnreleased) {
                    throw new ChangelogException('a second "## Unreleased" heading', $number);
                }
                $foundUnreleased = $foundUnreleased || $inUnreleased;
                $section = null;
                $current = null;

                continue;
            }
            if (!$inUnreleased) {
                continue;
            }
            if (preg_match('/^### (.+?)\s*$/', $line, $m) === 1) {
                $fragment && self::requireEntries($entries, $section, $sectionLine);
                $section = ChangelogSection::tryFrom($m[1]) ?? throw new ChangelogException(sprintf(
                    'Unknown section "%s"%s, expected one of: %s',
                    $m[1],
                    $fragment ? '' : ' under Unreleased',
                    implode(', ', array_map(static fn (ChangelogSection $s): string => $s->value, ChangelogSection::cases())),
                ), $number);
                if ($fragment && isset($entries[$section->value])) {
                    throw new ChangelogException(sprintf('a second "### %s"', $section->value), $number);
                }
                $sectionLine = $number;
                $current = null;

                continue;
            }
            if (trim($line) === '') {
                $current = null;

                continue;
            }
            if (preg_match(ChangelogReleases::DEFINITION, $line) === 1) {
                if ($fragment) {
                    throw new ChangelogException('a fragment has no link definitions: the release adds the pull request link, and other links can be inline', $number);
                }
                $current = null;

                continue;
            }
            if ($section === null) {
                throw new ChangelogException('entries go under a ### heading', $number);
            }
            if (preg_match('/^- (.*)$/', $line, $m) === 1) {
                $entries[$section->value][] = $m[1];
                $bullets[$section->value][] = $line;
                $current = array_key_last($entries[$section->value]);
            } elseif ($current !== null && preg_match('/^\s+- (.*)$/', $line, $m) === 1) {
                $entries[$section->value][$current] .= "\n- " . $m[1];
                $bullets[$section->value][$current] .= "\n" . $line;
            } elseif ($current !== null && preg_match('/^\s+(\S.*)$/', $line, $m) === 1) {
                $entries[$section->value][$current] .= $joiner . $m[1];
                $bullets[$section->value][$current] .= "\n" . $line;
            } else {
                throw new ChangelogException('expected a "- " entry, an indented continuation of one, or a ### heading', $number);
            }
        }
        $fences->end();
        if (!$foundUnreleased) {
            throw new ChangelogException('No "## Unreleased" section found');
        }
        if ($fragment) {
            self::requireEntries($entries, $section, $sectionLine);
            $entries === [] && throw new ChangelogException('a fragment needs a "### " section with a "- " entry, and this has no entries');
        }

        return new Fragment($bullets, new UnreleasedChanges($entries));
    }

    /**
     * @param array<string, list<string>> $entries
     * @throws ChangelogException when $section has no entries
     */
    private static function requireEntries(array $entries, ?ChangelogSection $section, int $line): void
    {
        if ($section !== null && !isset($entries[$section->value])) {
            throw new ChangelogException(sprintf('"### %s" has no entries', $section->value), $line);
        }
    }
}
