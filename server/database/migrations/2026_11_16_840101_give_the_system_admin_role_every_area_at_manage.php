<?php

/*
 * The starting System admin role of a system already installed is stored with every area at manage, as a
 * fresh install now makes it (docs/design.md D295, PRM-3). A role that carries the global admin
 * permission gives every permission whatever its stored levels, so this changes nothing anyone may do:
 * it makes the role as stored agree with what it gives, so no list or page shows it at a lower level.
 * The role is found by the key it was made with (roles.starting_key), whatever an admin has since called
 * it, and is changed only where it still carries the global admin permission: a role an admin has taken
 * that permission away from is left alone, and where the role was deleted or never made, as on a fresh
 * install, which has no role yet when this runs, nothing changes. The change goes through the roles' own
 * service, audited as the system's doing.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Audit\Actor;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'install:startingRoles';

    /**
     * Store the starting system admin role with every area at manage, where it still carries the global
     * admin permission.
     *
     * @throws LogicException When the roles' service refuses the change.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function (): void {
            $roles = app(RoleService::class);
            $holdings = app(RoleHoldings::class);
            $key = StartingRoles::keyOf(StartingRoles::SYSTEM_ADMIN);
            $manage = AreaLevels::everywhere(Level::Manage);
            foreach ($holdings->inUse()->where('starting_key', $key)->orderBy('id')->get() as $role) {
                $carried = $holdings->apartOf([$role])[$role->id] ?? [];
                if (! in_array(Permission::SystemGlobalAdmin, $carried, true) || $role->levels()->all() === $manage->all()) {
                    continue;
                }
                $changed = $roles->change($role, null, $manage, null, ActedBy::system());
                if ($changed instanceof Refusal) {
                    throw new LogicException("The system admin role was not changed: {$changed->devMessage}");
                }
            }
        });
    }
};
