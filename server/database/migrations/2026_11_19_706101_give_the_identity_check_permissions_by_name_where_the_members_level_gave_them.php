<?php

/*
 * Recording an identity check, members.identityCheck.record, and reading the checks,
 * members.identityCheck.view, now stand apart from the levels (docs/design.md MEM-18, MEM-22, PRM-2,
 * PRM-3), so that the people who teach the orientation can be given the check without the rest of the
 * members area. Until now the members area gave them: recording at edit or above, reading at view or
 * above. So that nobody loses either, each role in use, and each certification, whose stored level in the
 * members area gave one of them is given it by name, as a fresh install's starting roles now carry it.
 * What each record holds by name otherwise stays. A role changes through the roles' own service, and a
 * certification's permission is written through its audited model, each as the system's doing; what
 * callers' holdings gave is forgotten after. An integration key and a personal token hold what their
 * maker's or their person's roles and certifications give, so they keep it with them. A record that
 * carries one already is left as it is, so a second run changes nothing. A fresh install has no role and
 * no certification yet when this runs, and changes nothing.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Contracts\Permissions\HoldingsCache;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationPermissionApart;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Audit\Actor;
use App\Support\Permissions\AreaLevels;
use App\Support\Refusal;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:identityCheckApart';

    /**
     * Give each role and each certification the permissions its members level gave, by name, where it
     * does not carry them yet.
     *
     * @throws LogicException When the roles' service refuses the change.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, function (): void {
            $roles = app(RoleService::class);
            $holdings = app(RoleHoldings::class);
            foreach ($holdings->inUse()->orderBy('id')->get() as $role) {
                $carried = $holdings->apartOf([$role])[$role->id] ?? [];
                $missing = array_values(array_filter($this->gaveOf($role->levels()), static fn (Permission $permission): bool => ! in_array($permission, $carried, true)));
                if ($missing === []) {
                    continue;
                }
                $changed = $roles->change($role, null, null, [...$carried, ...$missing], ActedBy::system());
                if ($changed instanceof Refusal) {
                    throw new LogicException("The role {$role->public_id} was not given the identity check permissions: {$changed->devMessage}");
                }
            }
            foreach ((new Certification)->newQuery()->orderBy('id')->lockForUpdate()->get() as $certification) {
                $carried = (new CertificationPermissionApart)->newQuery()->where('certification_id', $certification->id)->pluck('permission')->all();
                foreach ($this->gaveOf($certification->levels()) as $permission) {
                    if (! in_array($permission->value, $carried, true)) {
                        (new CertificationPermissionApart(['certification_id' => $certification->id, 'permission' => $permission->value]))->save();
                    }
                }
            }
            app(HoldingsCache::class)->forget();
        });
    }

    /**
     * The identity check permissions a record's stored levels gave before they stood apart: recording at
     * members edit or above, reading at members view or above.
     *
     * @param  AreaLevels  $levels  The record's stored levels.
     * @return list<Permission>
     */
    private function gaveOf(AreaLevels $levels): array
    {
        $members = $levels->of(Area::Members);
        $gave = [];
        if ($members->includes(Level::Edit)) {
            $gave[] = Permission::MembersIdentityCheckRecord;
        }
        if ($members->includes(Level::View)) {
            $gave[] = Permission::MembersIdentityCheckView;
        }

        return $gave;
    }
};
