<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

use App\Support\PublicId;

/**
 * The record a row belongs to, where the trail names the row through it (docs/design.md AUD-7): an invoice's
 * line is named by its invoice, a session's instructor by its session.
 */
final readonly class AuditRecordParent
{
    /**
     * @param  string  $type  The parent's type of record, such as invoice or session.
     * @param  PublicId  $id  The parent's public id.
     * @param  ?string  $name  The parent's name as it stands when the trail is read; null where its type has none.
     */
    public function __construct(
        public string $type,
        public PublicId $id,
        public ?string $name,
    ) {}
}
