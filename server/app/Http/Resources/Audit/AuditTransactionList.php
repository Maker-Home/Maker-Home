<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;

/**
 * One page of the audit trail's transactions, newest first (AUD-7, API-5).
 */
#[Example(['recordsNotFollowed' => 0])]
final readonly class AuditTransactionList
{
    /**
     * @param  list<AuditTransaction>  $items  The transactions, each whole.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     * @param  ?string  $previousCursor  The cursor of the page before; null on the first page.
     * @param  ?int  $totalSize  How many transactions the list holds for this caller under the filters sent, counted to 10,000; left out unless `returnTotalSize` is sent, and where the count was stopped for its time.
     * @param  ?bool  $totalSizeIsMore  Whether the count stopped at 10,000 and the list holds more; given with `totalSize`.
     * @param  int  $recordsNotFollowed  For a person's history (`aboutPersonId`), how many of their records
     *                                   were found and not followed to the records that refer to them,
     *                                   because one read follows at most a fixed number of records: above
     *                                   zero, the history is cut short on every page, and the transactions
     *                                   of the records that refer to those are left out, such as a
     *                                   membership's paid periods. Narrow the read by
     *                                   `recordType` and `recordId`, or by time, to see them. Zero when
     *                                   the history is whole, and for any other filter.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public ?string $previousCursor,
        #[MayBeLeftOut] public ?int $totalSize,
        #[MayBeLeftOut] public ?bool $totalSizeIsMore,
        public int $recordsNotFollowed,
    ) {}
}
