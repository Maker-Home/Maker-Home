<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Enums\Catalogue\VisibilityClass;

/**
 * One page of the trail, newest first, the cursor of the next page, the people whose kept-apart values
 * the page shows with the classes shown of each, whose reading the caller may have to record
 * (docs/design.md AUD-2), and, for a person's history, whether it was cut short at the ceiling of the
 * records one read follows (AUD-7).
 */
final readonly class AuditPage
{
    /**
     * @param  list<AuditEntryView>  $entries  The entries, newest first.
     * @param  ?string  $nextCursor  The sealed cursor of the next page; null on the last page.
     * @param  ?string  $previousCursor  The cursor of the page before; null on the first page.
     * @param  array<string, list<VisibilityClass>>  $shownFor  The people whose kept-apart values the page shows, by their public ids as the trail names them, each with the visibility classes of the values shown.
     * @param  int  $recordsNotFollowed  How many of the person's records were found and not followed to the records that refer to them, past the ceiling; none when the history is whole.
     * @param  ?int  $totalSize  How many entries the filter asks for on every page, to the count's limit; null where not asked, or where the count was stopped for its time.
     * @param  ?bool  $totalSizeIsMore  Whether the filter asks for more than the count's limit; null where the total is.
     */
    public function __construct(
        public array $entries,
        public ?string $nextCursor,
        public ?string $previousCursor,
        public array $shownFor = [],
        public int $recordsNotFollowed = 0,
        public ?int $totalSize = null,
        public ?bool $totalSizeIsMore = null,
    ) {}
}
