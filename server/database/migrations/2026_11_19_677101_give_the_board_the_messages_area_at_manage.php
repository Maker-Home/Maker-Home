<?php

/*
 * The starting Board member role of a system already installed holds the messages area at manage, as a fresh
 * install now makes it (docs/design.md CNT-7, PRM-3): the board manages agreements, and an agreement is a
 * document that must be signed, made, read and retired as a document, which managing the messages area gives.
 * The role is found by the key it was made with (roles.starting_key), whatever an admin has since called it,
 * and is changed only where its messages level is still edit, the level it was made with: a role whose level
 * an admin has changed is left as they set it. Where the role was deleted or never made, as on a fresh
 * install, which has no role yet when this runs, nothing changes. The change goes through the roles' own
 * service, audited as the system's doing.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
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
     * Raise the starting board role's messages level to manage, where it is still the edit it was made with.
     *
     * @throws LogicException When the roles' service refuses the change.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function (): void {
            $roles = app(RoleService::class);
            $holdings = app(RoleHoldings::class);
            foreach ($holdings->inUse()->where('starting_key', StartingRoles::keyOf(StartingRoles::BOARD))->orderBy('id')->get() as $role) {
                $levels = $role->levels();
                if ($levels->of(Area::Messages) !== Level::Edit) {
                    continue;
                }
                $changed = $roles->change($role, null, new AreaLevels([...$levels->all(), Area::Messages->value => Level::Manage]), null, ActedBy::system());
                if ($changed instanceof Refusal) {
                    throw new LogicException("The board role was not changed: {$changed->devMessage}");
                }
            }
        });
    }
};
