<?php

/*
 * The starting Membership role of a system already installed carries assigning and unassigning an access
 * card, as a fresh install now makes it (docs/design.md ACC-18, PRM-3). The role is found by the key it
 * was made with (roles.starting_key), whatever an admin has since called it, and only a role still in use
 * is changed; one that carries either already keeps what it has and gains the other. Where the role was
 * retired or never made, as on a fresh install, which has no role yet when this runs, nothing changes.
 * The change goes through the roles' own service, audited as the system's doing.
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
     * Give the starting Membership role the two permissions of the access cards that stand apart.
     *
     * @throws LogicException When the roles' service refuses the change.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function (): void {
            $roles = app(RoleService::class);
            $holdings = app(RoleHoldings::class);
            $added = [Permission::AccessAccessCardAssign, Permission::AccessAccessCardUnassign];
            foreach ($holdings->inUse()->where('starting_key', StartingRoles::keyOf('Membership'))->orderBy('id')->get() as $role) {
                $carried = $holdings->apartOf([$role])[$role->id] ?? [];
                $missing = array_values(array_filter($added, static fn (Permission $permission): bool => ! in_array($permission, $carried, true)));
                if ($missing === []) {
                    continue;
                }
                $changed = $roles->change($role, null, null, [...$carried, ...$missing], ActedBy::system());
                if ($changed instanceof Refusal) {
                    throw new LogicException("The membership role was not changed: {$changed->devMessage}");
                }
            }
        });
    }
};
