<?php

declare(strict_types=1);

namespace Tests\Support\Roles;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\GivenPermissions;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;

/**
 * Gives a person a role that holds exactly the permissions a test names (docs/design.md PRM-1, PRM-3), held with
 * a limit where one is given, so each test names what it tests; or a role that holds every permission a role can
 * be given, but the global admin permission and the two marks of a frontend's key.
 */
trait GivesPermissions
{
    /**
     * Give a person a new role holding exactly these permissions.
     *
     * @param  Person  $person  The person.
     * @param  list<Permission>  $permissions  The permissions the role holds.
     * @param  ?HoldingLimit  $limit  The limit the role is held under; null for none.
     *
     * @throws \LogicException When the role cannot be given.
     */
    protected function givePermissions(Person $person, array $permissions, ?HoldingLimit $limit = null): Role
    {
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.bin2hex(random_bytes(6)), $permissions));
        $given = $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system(), $limit);
        if ($given instanceof Refusal) {
            throw new \LogicException("The role was not given: {$given->devMessage}");
        }

        return $role;
    }

    /**
     * Give a person a new role holding every permission a role can be given, but the global admin permission and
     * the two marks of a frontend's key.
     *
     * @param  Person  $person  The person.
     * @param  ?HoldingLimit  $limit  The limit the role is held under; null for none.
     *
     * @throws \LogicException When the role cannot be given.
     */
    protected function giveEveryPermission(Person $person, ?HoldingLimit $limit = null): Role
    {
        return $this->givePermissions($person, self::everyPermissionARoleCanBeGiven(), $limit);
    }

    /**
     * Every permission a role can be given, but the global admin permission and the two marks of a frontend's key,
     * in the catalogue's order.
     *
     * @return list<Permission>
     */
    protected static function everyPermissionARoleCanBeGiven(): array
    {
        return array_values(array_filter(GivenPermissions::givenByAnyRole(), static fn (Permission $permission): bool => ! in_array($permission, [Permission::SystemGlobalAdmin, Permission::SystemCallerAddressState, Permission::SystemSignInPass], true)));
    }
}
