<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

use App\Support\PublicId;

/**
 * The record an audit entry is about (docs/design.md AUD-1, OPS-11).
 */
final readonly class AuditRecord
{
    /**
     * @param  string  $type  The type of record, such as person or membership.
     * @param  ?PublicId  $id  The record's public id; null for a record that has none: a database migration.
     * @param  ?string  $name  The record's name as it stands when the trail is read: a person's display name, a
     *                         session's title, a plan's name, as a reference names it (API-4); for a database
     *                         migration, the migration's name as the trail keeps it; for a personal token's
     *                         sign-in session, the token's name. Null where the record is gone, or its type has no name.
     */
    public function __construct(
        public string $type,
        public ?PublicId $id,
        public ?string $name,
    ) {}
}
