<?php

/*
 * The starting Membership role of a system already installed is given revoking another person's phone
 * enrolled for the badge, access.badgeEnrollment.revoke, as a fresh install now gives it (docs/design.md
 * ACC-18, ACC-28, PRM-3): it goes with unbinding a card, which that role does for anyone, and it now
 * stands apart from the levels, so no level of access gives it. The role is found by the key it was made
 * with (roles.starting_key), whatever an admin has since called it. The change goes through the roles'
 * own service, audited as the system's doing. A role that carries it already is left as it is. A fresh
 * install has no role yet when this runs, and changes nothing.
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

    /** The starting name of the role, by which its key is found. */
    private const string ROLE = 'Membership';

    /**
     * Give the starting membership role the permission, where it does not carry it yet.
     *
     * @throws LogicException When the roles' service refuses the change.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function (): void {
            $roles = app(RoleService::class);
            $holdings = app(RoleHoldings::class);
            foreach ($holdings->inUse()->where('starting_key', StartingRoles::keyOf(self::ROLE))->orderBy('id')->get() as $role) {
                $carried = $holdings->apartOf([$role])[$role->id] ?? [];
                if (in_array(Permission::AccessBadgeEnrollmentRevoke, $carried, true)) {
                    continue;
                }
                $changed = $roles->change($role, null, null, [...$carried, Permission::AccessBadgeEnrollmentRevoke], ActedBy::system());
                if ($changed instanceof Refusal) {
                    throw new LogicException("The membership role was not given revoking another person's phone: {$changed->devMessage}");
                }
            }
        });
    }
};
