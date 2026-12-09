<?php

declare(strict_types=1);

namespace OpenTelemetry\DevTools\Tests\Unit\Package\Changelog;

use OpenTelemetry\DevTools\Package\Changelog\ChangelogSection;
use OpenTelemetry\DevTools\Package\Changelog\UnreleasedChanges;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OpenTelemetry\DevTools\Package\Changelog\UnreleasedChanges
 */
class UnreleasedChangesTest extends TestCase
{
    public function test_with_has_the_entries_of_both_in_section_order(): void
    {
        $changes = (new UnreleasedChanges(['Fixed' => ['A bug.'], 'Added' => ['A thing.']]))
            ->with(new UnreleasedChanges(['Fixed' => ['Another bug.'], 'Breaking changes' => ['Dropped X.']]));

        $this->assertSame(
            ['Breaking changes' => ['Dropped X.'], 'Added' => ['A thing.'], 'Fixed' => ['A bug.', 'Another bug.']],
            $changes->all(),
        );
    }

    public function test_with_nothing_is_empty(): void
    {
        $this->assertTrue((new UnreleasedChanges([]))->with(new UnreleasedChanges([]))->isEmpty());
        $this->assertSame(['A bug.'], (new UnreleasedChanges([]))->with(new UnreleasedChanges(['Fixed' => ['A bug.']]))->entries(ChangelogSection::Fixed));
    }
}
