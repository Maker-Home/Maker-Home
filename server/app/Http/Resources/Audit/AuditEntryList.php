<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

/**
 * One page of the audit trail, newest first (docs/design.md AUD-7, API-5).
 */
final readonly class AuditEntryList
{
    /**
     * @param  list<AuditEntry>  $items  The entries.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     * @param  int  $recordsNotFollowed  For a person's history (`aboutPersonId`), how many of their records
     *                                   were found and not followed to the records that refer to them,
     *                                   because one read follows at most a fixed number of records: above
     *                                   zero, the history is cut short on every page, and the entries of
     *                                   the records that refer to those are left out, such as a
     *                                   membership's paid periods and pauses. Narrow the read by
     *                                   `recordKind` and `recordId`, or by time, to see them. Zero when
     *                                   the history is whole, and for any other filter.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public int $recordsNotFollowed,
    ) {}
}
