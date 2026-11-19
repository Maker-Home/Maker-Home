<?php

/*
 * The starting Membership role of a system already installed holds certifications at edit, as a fresh
 * install now makes it (docs/design.md PRM-3, MEM-22), so that whoever holds it grants a certification by
 * hand and does every step of bringing a new member on. The role is found by the key it was made with
 * (roles.starting_key), whatever an admin has since called it, and is changed only where its
 * certifications level is still view: a level an admin set to anything else is left alone, and where the
 * role was deleted or never made, as on a fresh install, which has no role yet when this runs, nothing
 * changes. The change goes through the roles' own service, audited as the system's doing.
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
     * Raise the starting membership role's certifications level from view to edit, where it is still view.
     *
     * @throws LogicException When the roles' service refuses the change.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function (): void {
            $roles = app(RoleService::class);
            $holdings = app(RoleHoldings::class);
            $key = StartingRoles::keyOf(StartingRoles::MEMBERSHIP);
            foreach ($holdings->inUse()->where('starting_key', $key)->orderBy('id')->get() as $role) {
                $levels = $role->levels();
                if ($levels->of(Area::Certifications) !== Level::View) {
                    continue;
                }
                $raised = new AreaLevels([Area::Certifications->value => Level::Edit] + $levels->all());
                $changed = $roles->change($role, null, $raised, null, ActedBy::system());
                if ($changed instanceof Refusal) {
                    throw new LogicException("The membership role was not changed: {$changed->devMessage}");
                }
            }
        });
    }
};
