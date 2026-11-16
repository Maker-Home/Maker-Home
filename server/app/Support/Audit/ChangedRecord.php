<?php

declare(strict_types=1);

namespace App\Support\Audit;

/**
 * A record a transaction changed, as the audit path hands it on just before the transaction commits
 * (docs/design.md AUD-1): its type, as the trail names it, and its public id. Never a value of it.
 */
final readonly class ChangedRecord
{
    /**
     * @param  string  $type  The type of record: `person`, `membership`.
     * @param  string  $publicId  The record's public id.
     */
    public function __construct(
        public string $type,
        public string $publicId,
    ) {}
}
