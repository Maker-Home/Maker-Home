<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Enums\Catalogue\Permission;
use App\Support\Api\Caller;

/**
 * Which records of a list a caller may act on now by a permission an instructor holds over their own class
 * (docs/design.md EVT-11, PRM-8, PRM-15): the permission function's own answer, for a list that shows on
 * each record whether the action is offered, as the calendar shows whether its caller may take a class's
 * attendance.
 */
interface TaughtRecords
{
    /**
     * The records the caller holds the permission for, by a live role or a key's grant for every record,
     * or through the relationship `instructor` with their second factor live. Asking is no use of a role,
     * so no holding is stamped, and who teaches the records is found once for the list, never once for
     * each. It is for sessions alone, and a record of another type is refused as a fault of the code.
     *
     * @template TRecord of InstructedRecord
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  list<TRecord>  $records  The records, each a session.
     * @return list<TRecord> Those held, in the list's order.
     *
     * @throws \LogicException When a record is not a session.
     */
    public function listGranted(Caller $caller, Permission $permission, array $records): array;

    /**
     * The records the caller holds each of some permissions for, as {@see listGranted()} answers each, with
     * who teaches the records found at most once for them all.
     *
     * @template TRecord of InstructedRecord
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Permission>  $permissions  The permissions.
     * @param  list<TRecord>  $records  The records, each a session.
     * @return array<string, list<TRecord>> By each permission's value, every one given among them.
     *
     * @throws \LogicException When a record is not a session.
     */
    public function listGrantedByPermission(Caller $caller, array $permissions, array $records): array;
}
