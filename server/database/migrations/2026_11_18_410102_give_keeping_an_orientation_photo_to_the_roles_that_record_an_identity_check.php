<?php

/*
 * Each starting role of a system already installed that may record an identity check is given keeping a
 * person's orientation photo, members.orientationPhoto.set, as a fresh install now gives it (docs/design.md
 * MEM-13, MEM-18, PRM-3): the check and the photo are one step of bringing a member on at orientation, and
 * the photo's permission stands apart from the levels, so no level gives it. A starting role is found by
 * the key it was made with (roles.starting_key), whatever an admin has since called it, and is given it
 * where what it gives now holds recording an identity check. The change goes through the roles' own
 * service, audited as the system's doing. A role that carries it already is left as it is. A fresh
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
use App\Support\Refusal;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'install:startingRoles';

    /**
     * Give each such starting role the permission, where it does not carry it yet.
     *
     * @throws LogicException When the roles' service refuses the change.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function (): void {
            $roles = app(RoleService::class);
            $holdings = app(RoleHoldings::class);
            foreach ($holdings->inUse()->whereNotNull('starting_key')->orderBy('id')->get() as $role) {
                $carried = $holdings->apartOf([$role])[$role->id] ?? [];
                if (in_array(Permission::MembersOrientationPhotoSet, $carried, true) || ! in_array(Permission::MembersIdentityCheckRecord, $holdings->gives($role), true)) {
                    continue;
                }
                $changed = $roles->change($role, null, null, [...$carried, Permission::MembersOrientationPhotoSet], ActedBy::system());
                if ($changed instanceof Refusal) {
                    throw new LogicException("The role {$role->starting_key} was not given keeping an orientation photo: {$changed->devMessage}");
                }
            }
        });
    }
};
