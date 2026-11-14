<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Enums\Catalogue\VisibilityClass;

/**
 * One page of the trail, newest first, where the next page starts, the people whose kept-apart values
 * the page shows with the classes shown of each, whose reading the caller may have to record
 * (docs/design.md AUD-2), and, for a person's history, whether it was cut short at the ceiling of the
 * records one read follows (AUD-7).
 */
final readonly class AuditPage
{
    /**
     * @param  list<AuditEntryView>  $entries  The entries, newest first.
     * @param  ?int  $nextBefore  The position to read before for the next page; null on the last page.
     * @param  array<string, list<VisibilityClass>>  $shownFor  The people whose kept-apart values the page shows, by their public ids as the trail names them, each with the visibility classes of the values shown.
     * @param  int  $recordsNotFollowed  How many of the person's records were found and not followed to the records that refer to them, past the ceiling; none when the history is whole.
     */
    public function __construct(
        public array $entries,
        public ?int $nextBefore,
        public array $shownFor = [],
        public int $recordsNotFollowed = 0,
    ) {}
}
