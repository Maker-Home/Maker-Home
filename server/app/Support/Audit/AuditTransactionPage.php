<?php

declare(strict_types=1);

namespace App\Support\Audit;

/**
 * One page of the trail's transactions, newest first, the cursor of the next page and, for a person's
 * history, whether it was cut short at the ceiling of the records one read follows (docs/design.md AUD-7).
 */
final readonly class AuditTransactionPage
{
    /**
     * @param  list<AuditTransactionView>  $transactions  The transactions, newest first, each whole.
     * @param  ?string  $nextCursor  The sealed cursor of the next page; null on the last page.
     * @param  ?string  $previousCursor  The cursor of the page before; null on the first page.
     * @param  int  $recordsNotFollowed  How many of the person's records were found and not followed to the records that refer to them, past the ceiling; none when the history is whole.
     * @param  ?int  $totalSize  How many transactions the filter asks for on every page, to the count's limit; null where not asked, or where the count was stopped for its time.
     * @param  ?bool  $totalSizeIsMore  Whether the filter asks for more than the count's limit; null where the total is.
     */
    public function __construct(
        public array $transactions,
        public ?string $nextCursor,
        public ?string $previousCursor,
        public int $recordsNotFollowed = 0,
        public ?int $totalSize = null,
        public ?bool $totalSizeIsMore = null,
    ) {}
}
