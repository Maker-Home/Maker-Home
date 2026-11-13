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
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
