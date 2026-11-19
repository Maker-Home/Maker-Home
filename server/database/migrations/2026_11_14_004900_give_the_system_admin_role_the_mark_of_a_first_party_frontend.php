<?php

/*
 * The starting System admin role of a system already installed is given the mark of a first-party
 * frontend, system.signIn.pass, as a fresh install now gives it (docs/design.md PRM-3, PRM-12, API-17,
 * API-13): no person uses the mark, and a system admin holds it only so as to give it to a frontend's
 * key, under the rule that a key never holds more than its maker. The role is found by the key it was
 * made with (roles.starting_key), whatever an admin has since called it, and is changed only where it
 * still carries the global admin permission and stating a caller's address, the permission a frontend's
 * key is made with: a role an admin has taken that power away from is left alone. The change goes
 * through the roles' own service, audited as the system's doing. A fresh install has no role yet when
 * this runs, and changes nothing.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Audit\Actor;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'install:startingRoles';

    /**
     * Give the starting system admin role the mark, where it still carries the powers it was made with.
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
            foreach ($holdings->inUse()->where('starting_key', $key)->orderBy('id')->get() as $role) {
                $carried = $holdings->apartOf([$role])[$role->id] ?? [];
                if (! in_array(Permission::SystemGlobalAdmin, $carried, true) || ! in_array(Permission::SystemCallerAddressState, $carried, true) || in_array(Permission::SystemSignInPass, $carried, true)) {
                    continue;
                }
                $changed = $roles->change($role, null, null, [...$carried, Permission::SystemSignInPass], ActedBy::system());
                if ($changed instanceof Refusal) {
                    throw new LogicException("The system admin role was not given the mark: {$changed->devMessage}");
                }
            }
        });
    }
};
