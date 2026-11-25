<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Permissions\RoutePermission;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * The permission function until the permissions part binds its own: nobody holds anything, so every
 * operation that is not public is refused, and no field of a person is shown.
 */
final readonly class RefusingPermissionAnswer implements PermissionAnswer
{
    /**
     * Refused.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  ...$permissions  What the operation requires: one key, or the every-record key first.
     * @return Refusal Always `permissionMissing`, naming the first key.
     */
    #[\Override]
    public function forOperation(Caller $caller, Permission ...$permissions): Refusal
    {
        return StandardRefusals::permissionMissing($permissions[0] ?? RoutePermission::ALL_PERMISSIONS);
    }

    /**
     * Refused at the records, as the permission function refuses a record that is not the caller's, naming the
     * first key, which nobody holds here.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission|list<Permission>  $permission  What the operation requires: one key, or the every-record key first.
     * @param  object  $record  The record.
     * @return Refusal Always the refusal at the records.
     */
    #[\Override]
    public function forRecord(Caller $caller, Permission|array $permission, object $record): Refusal
    {
        $keys = $permission instanceof Permission ? [$permission] : $permission;

        return StandardRefusals::recordRefused($keys[0] ?? RoutePermission::ALL_PERMISSIONS);
    }

    /**
     * Never.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @return Refusal Always `permissionMissing`.
     */
    #[\Override]
    public function holdsForEveryRecord(Caller $caller, Permission $permission): Refusal
    {
        return StandardRefusals::permissionMissing($permission);
    }

    /**
     * None.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        return [];
    }
}
