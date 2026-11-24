<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Caller;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * "May this caller do this, to this record?" (docs/design.md PRM-11): the one permission function.
 *
 * It answers from the person's roles, their age band, any exception, their relationship to the record
 * (PRM-15) and the scope of the credential they came with (API-24). The API layer asks it twice for an
 * operation: once for the operation, before any record is looked at, and once for each record named in
 * the path, or, where the path names none and a relationship could give the permission, once for every
 * record. Laravel's gate hands every `can` to it. Nothing else checks a role, an age, a level, a
 * relationship or a scope by itself.
 */
interface PermissionAnswer
{
    /**
     * Whether the caller may use an operation that requires the permission, before any record is named:
     * true when the caller holds it, or could hold it for some record through a relationship.
     *
     * @param  Caller  $caller  Who is calling; never nobody, since the layer has refused that already.
     * @param  Permission  ...$permissions  What the operation requires: one key, or the every-record key first and
     *                                      its mine twin, either one answering.
     * @return true|Refusal A refusal with code `permissionMissing` (its devMessage names the permission)
     *                      or `secondFactorNeeded` (the role's powers are not live).
     */
    public function forOperation(Caller $caller, Permission ...$permissions): true|Refusal;

    /**
     * Whether the caller holds the permission for one record. A record that is not the caller's is
     * answered as not found, exactly as one that does not exist (SEC-10); but where only the caller's
     * roles would have given it and their powers are not live, the answer says the second factor is
     * needed (SEC-21).
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission|list<Permission>  $permission  What the operation requires: one key, or the every-record key
     *                                                   first and its mine twin, either one answering.
     * @param  object  $record  The record a path id was resolved to.
     * @return true|Refusal A refusal with code `notFound` or `secondFactorNeeded`.
     */
    public function forRecord(Caller $caller, Permission|array $permission, object $record): true|Refusal;

    /**
     * Whether the caller holds the permission for every record, by a live role or a key's grant, and not
     * only through a relationship: the question the layer asks of an operation whose path names no
     * record, such as a list of every role.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     * @return true|Refusal A refusal with code `permissionMissing`, or `secondFactorNeeded` where the
     *                      caller's roles give it and their powers are not live.
     */
    public function holdsForEveryRecord(Caller $caller, Permission $permission): true|Refusal;

    /**
     * The visibility classes of one person's fields that the caller may see (SEC-10).
     *
     * @param  Caller  $caller  Who is calling; nobody sees none.
     * @param  PublicId  $personId  The person the fields belong to.
     * @return list<VisibilityClass>
     */
    public function visibleClasses(Caller $caller, PublicId $personId): array;
}
