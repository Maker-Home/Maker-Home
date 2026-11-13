<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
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
     * @param  Permission  $permission  What the operation requires.
     * @return Refusal Always `permissionMissing`.
     */
    #[\Override]
    public function forOperation(Caller $caller, Permission $permission): Refusal
    {
        return StandardRefusals::permissionMissing($permission);
    }

    /**
     * Refused.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function forRecord(Caller $caller, Permission $permission, object $record): bool
    {
        return false;
    }

    /**
     * Never.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function holdsForEveryRecord(Caller $caller, Permission $permission): bool
    {
        return false;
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
