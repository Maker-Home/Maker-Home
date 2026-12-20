<?php

declare(strict_types=1);

namespace App\Support\Audit;

/**
 * One transaction of the trail as a reader is shown it (docs/design.md AUD-1, AUD-7): the entries one
 * commit wrote, in the trail's order, to a page of them, so one act that changed several records is read as one.
 */
final readonly class AuditTransactionView
{
    /**
     * @param  string  $id  The transaction's id, or for an entry written before the trail kept one, the entry's own id.
     * @param  non-empty-list<AuditEntryView>  $entries  Its first entries, oldest first: as many as a page holds.
     * @param  int  $entryCount  How many entries it holds in all.
     */
    public function __construct(
        public string $id,
        public array $entries,
        public int $entryCount,
    ) {}
}
