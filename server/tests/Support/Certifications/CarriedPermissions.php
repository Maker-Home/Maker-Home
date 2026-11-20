<?php

declare(strict_types=1);

namespace Tests\Support\Certifications;

use App\Enums\Catalogue\Area as PermissionArea;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\PermissionsWithin;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationPermissionApart;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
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
     * Give a certification what it carries, directly: each permission at its level in its area, or apart
     * where it stands apart, reaching everywhere or within its area or its course.
     *
     * @param  Certification  $certification  The certification.
     * @param  list<Permission>  $permissions  What it carries.
     * @param  ?PermissionsWithin  $within  Where they reach; null for everywhere.
     */
    protected function carry(Certification $certification, array $permissions, ?PermissionsWithin $within = null): Certification
    {
        [$levels, $apart] = self::levelsOf($permissions);
        DB::transaction(static function () use ($certification, $levels, $apart, $within): void {
            foreach (PermissionArea::cases() as $area) {
                $certification->setAttribute($area->value.'_level', $levels->of($area)->value);
            }
            $certification->permissions_within = $within?->value;
            $certification->save();
            foreach ($apart as $permission) {
                (new CertificationPermissionApart(['certification_id' => $certification->id, 'permission' => $permission->value]))->save();
            }
        });

        return $certification->refresh();
    }

    /**
     * Give a person a role of the test's own, held with a limit.
     *
     * @param  Person  $person  The person.
     * @param  list<Permission>  $permissions  What the role gives.
     * @param  HoldingLimit  $limit  The limit it is held with.
     */
    protected function giveWithin(Person $person, array $permissions, HoldingLimit $limit): void
    {
        [$levels, $apart] = self::levelsOf($permissions);
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Limited role '.bin2hex(random_bytes(6)), $levels, $apart));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system(), $limit));
    }

    /**
     * The levels and the permissions apart that give some permissions: in each area the highest level any
     * needs there.
     *
     * @param  list<Permission>  $permissions  The permissions.
     * @return array{0: AreaLevels, 1: list<Permission>}
     */
    private static function levelsOf(array $permissions): array
    {
        $levels = [];
        foreach (PermissionArea::cases() as $area) {
            $levels[$area->value] = Level::None;
        }
        $apart = [];
        foreach ($permissions as $permission) {
            $level = $permission->level();
            if ($level === null) {
                $apart[] = $permission;

                continue;
            }
            $area = $permission->area()->value;
            if (! $levels[$area]->includes($level)) {
                $levels[$area] = $level;
            }
        }

        return [new AreaLevels($levels), $apart];
    }
}
