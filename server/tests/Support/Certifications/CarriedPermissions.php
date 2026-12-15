<?php

declare(strict_types=1);

namespace Tests\Support\Certifications;

use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\PermissionsWithin;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationPermission;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\GrantLimit;
use App\Support\Permissions\RoleDefinition;
use Illuminate\Support\Facades\DB;

/**
 * The ground of the tests of who grants a certification that carries permissions (docs/design.md PRM-7,
 * CERT-4, CERT-11): a certification given what it carries directly, and a role of the test's own held
 * with a limit, each made by nobody on record.
 */
trait CarriedPermissions
{
    /**
     * Give a certification what it carries, directly: each permission held one by one, reaching everywhere or
     * within its area or its program.
     *
     * @param  Certification  $certification  The certification.
     * @param  list<Permission>  $permissions  What it carries.
     * @param  ?PermissionsWithin  $within  Where they reach; null for everywhere.
     */
    protected function carry(Certification $certification, array $permissions, ?PermissionsWithin $within = null): Certification
    {
        DB::transaction(static function () use ($certification, $permissions, $within): void {
            $certification->permissions_within = $within?->value;
            $certification->save();
            foreach ($permissions as $permission) {
                (new CertificationPermission(['certification_id' => $certification->id, 'permission' => $permission->value]))->save();
            }
        });

        return $certification->refresh();
    }

    /**
     * Give a person a role of the test's own, held with a limit.
     *
     * @param  Person  $person  The person.
     * @param  list<Permission>  $permissions  What the role gives.
     * @param  GrantLimit  $limit  The limit it is held with.
     */
    protected function grantWithin(Person $person, array $permissions, GrantLimit $limit): void
    {
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Limited role '.bin2hex(random_bytes(6)), $permissions));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($person, $role, null, ActedBy::system(), $limit));
    }
}
