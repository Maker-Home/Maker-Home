<?php

/*
 * The starting role for the people who staff the desk is named Employee (docs/design.md PRM-3, D242),
 * with its levels as they were. On a system already installed the role is found by the key it was made
 * with (roles.starting_key), whatever an admin has since called it, and is renamed only where it still
 * has the name it started with: a role an admin renamed keeps the admin's name. The change goes through
 * the roles' own service, audited as the system's doing. A fresh install has no role yet when this runs,
 * and changes nothing.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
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

    /** The key the role was made with, which does not change. */
    private const string KEY = 'frontDesk';

    /** The name the role started with. */
    private const string OLD_NAME = 'Front desk';

    /** The name it has now. */
    private const string NEW_NAME = 'Employee';

    /**
     * Rename the starting role of the desk, where it still has its old name.
     *
     * @throws LogicException When the roles' service refuses the change.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function (): void {
            $roles = app(RoleService::class);
            foreach (app(RoleHoldings::class)->inUse()->where('starting_key', self::KEY)->where('name', self::OLD_NAME)->orderBy('id')->get() as $role) {
                $changed = $roles->change($role, self::NEW_NAME, null, null, ActedBy::system());
                if ($changed instanceof Refusal) {
                    throw new LogicException("The starting role of the desk was not renamed: {$changed->devMessage}");
                }
            }
        });
    }
};
