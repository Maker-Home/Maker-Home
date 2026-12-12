<?php

declare(strict_types=1);

namespace Tests\Support\Roles;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\GrantedPermissions;
use App\Support\Permissions\GrantLimit;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;

/**
 * Gives a person a role that holds exactly the permissions a test names (docs/design.md PRM-1, PRM-3), held with
 * a limit where one is given, so each test names what it tests; a role that holds every permission a role can
 * be given, but the global admin permission and the two marks of a frontend's key, or every one of some areas;
 * or a starting role, by its starting key.
 */
trait GrantsPermissions
{
    /**
     * Give a person a new role holding exactly these permissions.
     *
     * @param  Person  $person  The person.
     * @param  list<Permission>  $permissions  The permissions the role holds.
     * @param  ?GrantLimit  $limit  The limit the role is held under; null for none.
     *
     * @throws \LogicException When the role cannot be given.
     */
    protected function grantRoleWithPermissions(Person $person, array $permissions, ?GrantLimit $limit = null): Role
    {
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.bin2hex(random_bytes(6)), $permissions));
        $this->grantRole($person, $role, $limit);

        return $role;
    }

    /**
     * Give a person a new role holding exactly these permissions, and answer the holding.
     *
     * @param  Person  $person  The person.
     * @param  list<Permission>  $permissions  The permissions the role holds.
     * @param  ?GrantLimit  $limit  The limit the role is held under; null for none.
     *
     * @throws \LogicException When the role cannot be given.
     */
    protected function grantPermissions(Person $person, array $permissions, ?GrantLimit $limit = null): RoleGrant
    {
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.bin2hex(random_bytes(6)), $permissions));

        return $this->grantRole($person, $role, $limit);
    }

    /**
     * Give a person the starting role of a starting key (`StartingRoles`, PRM-3), as an installed system holds
     * it, and answer the holding: what a test means by "an admin" of that role.
     *
     * @param  Person  $person  The person.
     * @param  string  $startingKey  The role's starting key, such as `membership` or `systemAdmin`.
     * @param  ?GrantLimit  $limit  The limit the role is held under; null for none.
     *
     * @throws \LogicException When no starting role has the key, or the role cannot be given.
     */
    protected function grantStartingRole(Person $person, string $startingKey, ?GrantLimit $limit = null): RoleGrant
    {
        $role = (new Role)->newQuery()->where('starting_key', $startingKey)->first();
        if (! $role instanceof Role) {
            throw new \LogicException("No starting role has the key {$startingKey}.");
        }

        return $this->grantRole($person, $role, $limit);
    }

    /**
     * Give a person a new role holding every permission a role can be given, but the global admin permission and
     * the two marks of a frontend's key.
     *
     * @param  Person  $person  The person.
     * @param  ?GrantLimit  $limit  The limit the role is held under; null for none.
     *
     * @throws \LogicException When the role cannot be given.
     */
    protected function grantRoleWithEveryPermission(Person $person, ?GrantLimit $limit = null): Role
    {
        return $this->grantRoleWithPermissions($person, self::everyPermissionARoleCanBeGranted(), $limit);
    }

    /**
     * Every permission a role can be given in these areas, in the catalogue's order, but those named: what a
     * test gives a caller who may do all of an area's work, or all of it but the one permission a refusal asks.
     *
     * @param  list<Area>  $areas  The areas.
     * @param  list<Permission>  $except  The permissions left out.
     * @return list<Permission>
     */
    protected static function everyPermissionOf(array $areas, array $except = []): array
    {
        return array_values(array_filter(self::everyPermissionARoleCanBeGranted(), static fn (Permission $permission): bool => in_array($permission->area(), $areas, true) && ! in_array($permission, $except, true)));
    }

    /**
     * Give a person a role, failing the test's setup where it is refused.
     *
     * @param  Person  $person  The person.
     * @param  Role  $role  The role.
     * @param  ?GrantLimit  $limit  The limit the role is held under; null for none.
     *
     * @throws \LogicException When the role cannot be given.
     */
    private function grantRole(Person $person, Role $role, ?GrantLimit $limit): RoleGrant
    {
        $given = $this->app->make(RoleGrantService::class)->grantRole($person, $role, null, ActedBy::system(), $limit);
        if ($given instanceof Refusal) {
            throw new \LogicException("The role was not given: {$given->devMessage}");
        }

        return $given;
    }

    /**
     * Every permission a role can be given, but the global admin permission and the two marks of a frontend's key,
     * in the catalogue's order.
     *
     * @return list<Permission>
     */
    protected static function everyPermissionARoleCanBeGranted(): array
    {
        return array_values(array_filter(GrantedPermissions::listGrantableToRoles(), static fn (Permission $permission): bool => ! in_array($permission, [Permission::SystemGlobalAdmin, Permission::SystemCallerAddressState, Permission::SystemSignInPass], true)));
    }
}
