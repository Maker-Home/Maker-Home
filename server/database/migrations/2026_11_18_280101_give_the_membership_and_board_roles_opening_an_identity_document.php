<?php

/*
 * The starting Membership and Board roles of a system already installed are given opening the image kept
 * of an identity document, members.identityDocument.open, as a fresh install now gives them
 * (docs/design.md SEC-35, PRM-3): the permission stands apart from the levels, so no level gives it. Each
 * role is found by the key it was made with (roles.starting_key), whatever an admin has since called it.
 * The change goes through the roles' own service, audited as the system's doing. A role that carries it
 * already is left as it is. A fresh install has no role yet when this runs, and changes nothing.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Support\Audit\Actor;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'install:startingRoles';

    /** The starting names of the roles, by which their keys are found. */
    private const array ROLES = [StartingRoles::MEMBERSHIP, StartingRoles::BOARD];

    /**
     * Give each starting role the permission, where it does not carry it yet.
     *
     * @throws LogicException When the roles' service refuses the change.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function (): void {
            $roles = app(RoleService::class);
            $holdings = app(RoleHoldings::class);
            $keys = array_values(array_filter(array_map(static fn (string $name): ?string => StartingRoles::keyOf($name), self::ROLES)));
            foreach ($holdings->inUse()->whereIn('starting_key', $keys)->orderBy('id')->get() as $role) {
                $carried = $holdings->apartOf([$role])[$role->id] ?? [];
                if (in_array(Permission::MembersIdentityDocumentOpen, $carried, true)) {
                    continue;
                }
                $changed = $roles->change($role, null, null, [...$carried, Permission::MembersIdentityDocumentOpen], null);
                if ($changed instanceof Refusal) {
                    throw new LogicException("A starting role was not given opening an identity document: {$changed->devMessage}");
                }
            }
        });
    }
};
