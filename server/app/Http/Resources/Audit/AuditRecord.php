<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The record an audit entry is about (AUD-1, OPS-11).
 */
#[Example(['type' => 'person', 'id' => 'Bs5kD8tL', 'name' => 'Sam Member'])]
final readonly class AuditRecord
{
    /**
     * @param  string  $type  The type of record, such as person or membership.
     * @param  ?PublicId  $id  The record's public id; null for a record that has none: a database migration.
     * @param  ?string  $name  The record's name as it stands when the trail is read: a person's display name, a
     *                         session's title, a plan's name, as a reference names it (API-4); for a database
     *                         migration, the migration's name as the trail keeps it; for a personal token's
     *                         sign-in session, the token's name; for a record that is gone or has no name of its own,
     *                         the values of its naming fields the entry holds. Null where there is none of these.
     * @param  ?AuditRecordParent  $parent  The record it belongs to, for a row that declares one, such as an invoice's
     *                                      line under its invoice or a message under its person; null for any other, or
     *                                      where it is gone.
     */
    public function __construct(
        public string $type,
        public ?PublicId $id,
        public ?string $name,
        public ?AuditRecordParent $parent,
    ) {}
}
