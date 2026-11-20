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
     * @param  ?PublicId  $id  The record's public id; null for a record that has none: a database migration, or a
     *                         read of who is in the building.
     * @param  ?string  $name  For a database migration, the migration's name as the trail keeps it; for a read of who
     *                         is in the building, `buildingRoster`; for a personal token's sign-in session, the
     *                         token's name; null for any other record.
     */
    public function __construct(
        public string $type,
        public ?PublicId $id,
        public ?string $name,
    ) {}
}
