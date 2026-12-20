<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Services\Audit\AuditRecordNames;

/**
 * The record a row belongs to, given beside the row (docs/design.md AUD-7): an invoice's line is named by its
 * invoice, and a message is given its person beside its own name. Read for a page of the trail at once ({@see AuditRecordNames}).
 */
final readonly class RecordParent
{
    /**
     * @param  string  $type  The parent's type, as the trail names it.
     * @param  string  $id  The parent's public id.
     * @param  ?string  $name  The parent's name as it stands; null where its type gives it none.
     */
    public function __construct(
        public string $type,
        public string $id,
        public ?string $name,
    ) {}
}
