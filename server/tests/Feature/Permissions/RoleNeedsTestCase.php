<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;

/**
 * The ground of the tests of a role that needs certifications (docs/design.md PRM-7, CERT-6, CERT-8,
 * CERT-9): roles of the test's own made through their service with what they need, given by nobody, and
 * certifications that expire, carrying nothing, so only the role gives what is asked.
 */
abstract class RoleNeedsTestCase extends CertificationSourcesTestCase
{
    /**
     * A role of the test's own that gives some permissions and needs some certifications, made by nobody.
     *
     * @param  list<Permission>  $permissions  What it gives: each at its level, or apart where it stands apart.
     * @param  list<Certification>  $needs  What it needs.
     */
    protected function roleNeeding(array $permissions, array $needs): Role
    {
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = Level::None;
        }
        $apart = [];
        foreach ($permissions as $permission) {
            $level = $permission->level();
            if ($level === null) {
                $apart[] = $permission;

                continue;
            }
            $part = $permission->area()->value;
            if (! $levels[$part]->includes($level)) {
                $levels[$part] = $level;
            }
        }
        $roles = $this->app->make(RoleService::class);
        $role = $roles->createAs(new RoleDefinition('Role '.bin2hex(random_bytes(6)), new AreaLevels($levels), $apart), ActedBy::system(), array_map(static fn (Certification $certification): string => $certification->public_id, $needs));
        $this->assertInstanceOf(Role::class, $role);

        return $role;
    }

    /**
     * Give a person a role, by nobody.
     *
     * @param  Person  $person  The person.
     * @param  Role  $role  The role.
     */
    protected function giveRole(Person $person, Role $role): RoleGrant
    {
        $grant = $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system());
        $this->assertInstanceOf(RoleGrant::class, $grant);

        return $grant;
    }

    /**
     * Set what a role needs, whole, by nobody.
     *
     * @param  Role  $role  The role.
     * @param  list<Certification>  $needs  What it needs from now.
     */
    protected function setNeeds(Role $role, array $needs): void
    {
        $changed = $this->app->make(RoleService::class)->change($role, null, null, null, ActedBy::system(), array_map(static fn (Certification $certification): string => $certification->public_id, $needs));
        $this->assertNotInstanceOf(Refusal::class, $changed);
    }

    /**
     * A certification that expires and carries nothing, given by hand.
     */
    protected function expiring(): Certification
    {
        return $this->carrying([], validityDays: self::VALIDITY_DAYS);
    }
}
