<?php

declare(strict_types=1);

namespace App\Http\Resources\TimeEntries;

/**
 * A page of a class's time entries (docs/design.md INS-2), in the meetings' order and then by name.
 */
final readonly class TimeEntryList
{
    /**
     * @param  list<TimeEntry>  $items  The entries.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
