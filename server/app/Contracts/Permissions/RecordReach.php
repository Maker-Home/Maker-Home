<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Support\Api\Caller;

/**
 * Through which relationships a caller reaches a record (docs/design.md PRM-11, PRM-15, SEC-33): the
 * permission function's own answer, for an operation that acts differently by how its record was
 * reached, such as a signature made on a handed-over screen, by the person themselves or by a guardian.
 * Nothing reads a token's scopes to decide that by itself.
 */
interface RecordReach
{
    /**
     * The relationships the permission's catalogue row names that the caller holds to the record and
     * their credential lets count: `scopeSubject` alone for a token issued for one record, and every other
     * for a token of everything, a personal token's among them. Empty where none does.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  object  $record  The record.
     * @return list<Relationship> In the catalogue row's order.
     */
    public function reachedThrough(Caller $caller, Permission $permission, object $record): array;

    /**
     * Whether a key that calls alone reaches the record by the permission only as the key of hardware
     * pointed at the record's event, a check-in tablet's (HW-11): its hardware reaches that event now, and
     * the key reaches the event and what is under it as an instructor of that one class does. False for
     * every other caller.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  object  $record  The record.
     */
    public function pointedAt(Caller $caller, Permission $permission, object $record): bool;
}
