<?php

declare(strict_types=1);

namespace OpenTelemetry\DevTools\Package\Changelog;

/**
 * A changelog fragment: the Unreleased entries of one pull request, kept in the package's
 * `.changelog/` directory until a release writes them into CHANGELOG.md.
 */
final class Fragment
{
    /**
     * @param array<string, list<string>> $bullets each entry as written, from its `- ` to its last
     *        line, keyed by ChangelogSection value
     */
    public function __construct(
        public readonly array $bullets,
        public readonly UnreleasedChanges $changes,
    ) {
    }
}
