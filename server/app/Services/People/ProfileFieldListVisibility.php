<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Caller;

/**
 * Who the list of profile fields gives the fields of the class admins keep for their own work
 * (docs/design.md MEM-13, SEC-10, SEC-11): a caller who sees that class of every person, or who manages
 * the fields. Anyone else is given the other fields alone, so a stranger does not learn what the
 * organization records about its members. The list and a field's neighbors both ask it here, once a call.
 */
final readonly class ProfileFieldListVisibility
{
    /**
     * @param  Authorizer  $permissions  Whether the caller sees the admins' class, or manages the fields.
     */
    public function __construct(private Authorizer $permissions) {}

    /**
     * Whether the caller is given the fields of the admins' class.
     *
     * @param  Caller  $caller  Who is asking.
     */
    public function withAdminFields(Caller $caller): bool
    {
        return $this->permissions->checkAllRecords($caller, VisibilityClass::Admin->getVisibilityPermission()) === true
            || $this->permissions->checkOperation($caller, Permission::MembersProfileFieldEdit) === true;
    }
}
