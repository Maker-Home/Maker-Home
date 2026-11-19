<?php

/*
 * The starting events and treasurer roles of a system already installed are given setting how the
 * instructors of a class are paid, money.payArrangement.set, as a fresh install now gives it
 * (docs/design.md INS-3, PRM-3): the permission stands apart from the levels, so no level gives it. A
 * starting role is found by the key it was made with (roles.starting_key), whatever an admin has since
 * called it. The change goes through the roles' own service, audited as the system's doing. A role that
 * carries it already is left as it is. A fresh install has no role yet when this runs, and changes nothing.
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
     * Give each of the two starting roles the permission, where it does not carry it yet.
     *
     * @throws LogicException When the roles' service refuses the change.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function (): void {
            $roles = app(RoleService::class);
            $holdings = app(RoleHoldings::class);
            $keys = [StartingRoles::keyOf(StartingRoles::EVENTS), StartingRoles::keyOf('Treasurer')];
            foreach ($holdings->inUse()->whereIn('starting_key', $keys)->orderBy('id')->get() as $role) {
                $carried = $holdings->apartOf([$role])[$role->id] ?? [];
                if (in_array(Permission::MoneyPayArrangementSet, $carried, true)) {
                    continue;
                }
                $changed = $roles->change($role, null, null, [...$carried, Permission::MoneyPayArrangementSet], ActedBy::system());
                if ($changed instanceof Refusal) {
                    throw new LogicException("The role {$role->starting_key} was not given setting instructor pay: {$changed->devMessage}");
                }
            }
        });
    }
};
