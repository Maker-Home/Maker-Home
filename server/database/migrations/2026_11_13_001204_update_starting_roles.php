<?php

/*
 * The starting roles of a system already installed, brought to what a fresh install now makes
 * (docs/design.md PRM-3, PRM-5, PRM-12, R59). The Instructor and Shop steward roles were made with no
 * limit, so either would reach every person: each is retired where nobody holds it, and where somebody
 * does it is left as it is and reported in the log, for a system admin to end those holdings and retire
 * it. The System admin role is given the permission to state a caller's address, so that a system admin
 * can make a frontend's key. Each role is found as the install made it, by its name and its levels; one
 * an admin has since changed is left alone. Every change goes through the roles' own service, audited as
 * the system's doing. A fresh install has no role yet when this runs, and changes nothing.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Models\Permissions\Role;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Audit\Actor;
use App\Support\Refusal;
use Illuminate\Database\Migrations\Migration;
use Psr\Log\LoggerInterface;

return new class extends Migration
{
    /** The roles to retire, as the install made them: name, then the levels in the order of the areas. */
    private const array UNLIMITED = [
        'Instructor' => ['view', 'none', 'work', 'work', 'none', 'work', 'none', 'none'],
        'Shop steward' => ['view', 'none', 'view', 'manage', 'manage', 'work', 'view', 'none'],
    ];

    /** The system admin role as the install made it. */
    private const string SYSTEM_ADMIN = 'System admin';

    /** The areas, in the order of the levels above. */
    private const array AREAS = ['members', 'money', 'events', 'certifications', 'access', 'messages', 'reports', 'system'];

    /** What the trail names as the cause. */
    private const string CAUSE = 'install:startingRoles';

    /**
     * Retire the two roles where nobody holds them, and give the system admin role its permission.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, function (): void {
            $roles = app(RoleService::class);
            $holdings = app(RoleHoldings::class);
            $log = app(LoggerInterface::class);
            foreach (self::UNLIMITED as $name => $levels) {
                foreach ($this->asMade($holdings, $name, $levels) as $role) {
                    if ($holdings->apartOf([$role]) !== []) {
                        continue;
                    }
                    $retired = $roles->retire($role, ActedBy::system());
                    if ($retired instanceof Refusal) {
                        $log->warning('A starting role with no limit is still held, so it was not retired', ['roleId' => $role->public_id, 'name' => $name, 'code' => $retired->codeText()]);
                    }
                }
            }
            foreach ($this->asMade($holdings, self::SYSTEM_ADMIN, null) as $role) {
                $carried = $holdings->apartOf([$role])[$role->id] ?? [];
                if (in_array(Permission::SystemGlobalAdmin, $carried, true) && ! in_array(Permission::SystemCallerAddressState, $carried, true)) {
                    $changed = $roles->change($role, null, null, [...$carried, Permission::SystemCallerAddressState], ActedBy::system());
                    if ($changed instanceof Refusal) {
                        throw new LogicException("The system admin role was not changed: {$changed->devMessage}");
                    }
                }
            }
        });
    }

    /**
     * The roles in use of a name, with the levels the install gave it where they are given.
     *
     * @param  RoleHoldings  $holdings  The roles in use.
     * @param  string  $name  The name.
     * @param  ?list<string>  $levels  The levels, in the order of the areas; null for any.
     * @return list<Role>
     */
    private function asMade(RoleHoldings $holdings, string $name, ?array $levels): array
    {
        $found = [];
        foreach ($holdings->inUse()->where('name', $name)->orderBy('id')->get() as $role) {
            $now = [];
            foreach (self::AREAS as $area) {
                $now[] = (string) $role->getAttribute($area.'_level');
            }
            if ($levels === null || $now === $levels) {
                $found[] = $role;
            }
        }

        return $found;
    }
};
