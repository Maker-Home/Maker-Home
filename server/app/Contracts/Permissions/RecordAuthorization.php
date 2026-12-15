<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Through which relationships a caller reaches a record (docs/design.md PRM-11, PRM-15, SEC-33): the
 * permission function's own answer, for an operation that acts differently by how its record was
 * reached, such as a signature made on a handed-over screen, by the person themselves or by a guardian.
 * Nothing reads a token's scopes to decide that by itself. Whether a read may show what an act would
 * need is asked here too, without counting as a use.
 */
interface RecordAuthorization
{
    /**
     * The relationships the permission's catalogue row names that the caller holds to the record and
     * their credential lets count: `scopeSubject` alone for a token issued for one record, and every other
     * for a token of everything, a personal token's among them. Empty where none does.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission|list<Permission>  $permission  The permission, or an every-record key and its mine twin.
     * @param  object  $record  The record.
     * @return list<Relationship> In the catalogue row's order.
     */
    public function listGrantingRelationships(Caller $caller, Permission|array $permission, object $record): array;

    /**
     * Whether the caller holds the permission for one record, as the permission function's answer for a
     * record gives it by the same rule, without stamping any holding as used and without noting a program
     * for the request's audit entries. It is for a read that only works out what to show, and is never the
     * guard of an act.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission|list<Permission>  $permission  The permission, or an every-record key and its mine twin.
     * @param  object  $record  The record.
     * @return true|Refusal A refusal as the answer for a record gives it: `notFound`, `permissionMissing` or `secondFactorNeeded`.
     */
    public function checkRecordUnstamped(Caller $caller, Permission|array $permission, object $record): true|Refusal;

    /**
     * Whether the caller holds the permission for every record, by a live role or a key's grant, as the
     * permission function's answer for every record gives it by the same rule, without stamping any holding
     * as used. It is for a read that only works out what an answer holds, which stamps a use where the
     * answer gives what the permission alone shows, and is never the guard of an act.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @return true|Refusal A refusal as the answer for every record gives it: `permissionMissing` or `secondFactorNeeded`.
     */
    public function checkAllRecordsUnstamped(Caller $caller, Permission $permission): true|Refusal;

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
    public function isPointedAt(Caller $caller, Permission $permission, object $record): bool;
}
