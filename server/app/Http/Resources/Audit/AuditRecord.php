<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

use App\Support\PublicId;

/**
 * The record an audit entry is about (docs/design.md AUD-1).
 */
final readonly class AuditRecord
{
    /**
     * @param  string  $kind  The kind of record, such as person or membership.
     * @param  PublicId  $id  The record's id.
     */
    public function __construct(
        public string $kind,
        public PublicId $id,
    ) {}
}
