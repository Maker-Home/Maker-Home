<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

use App\Support\PublicId;

/**
 * The record a row belongs to, drawn before the row (docs/design.md AUD-7): an invoice's line is named by its
 * invoice, a session's instructor by its session, and a message, named by its notification, is under its person.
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
