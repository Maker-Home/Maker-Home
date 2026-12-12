<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * One page of records from a source (docs/design.md MIG-2).
 */
final readonly class ImportPage
{
    /**
     * @param  list<ImportedRecord>  $records  The records, in the source's order.
     * @param  ?string  $nextCursor  Where the next page starts; null on the last page.
     * @param  ?string  $skippedReason  Where the source declares it reads the type and its own settings leave
     *                                  it unread, so it gives none, why, in words for an admin; null otherwise.
     */
    public function __construct(
        public array $records,
        public ?string $nextCursor,
        public ?string $skippedReason = null,
    ) {}
}
