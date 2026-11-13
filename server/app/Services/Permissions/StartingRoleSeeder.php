<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\ActorContext;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\CredentialKind;
use App\Support\Audit\Actor;
use App\Support\Permissions\StartingRoles;
use Illuminate\Database\ConnectionInterface;

/**
 * Makes the starting roles (docs/design.md PRM-3) as ordinary roles through {@see RoleService}, audited
 * as the system's doing at install. Run by the migration that follows the roles' tables, so a fresh
 * install has them and an upgrade makes them once.
 *
 * It makes them only into a system that has never had a role, under the roles' lock, so running it again,
 * as a migration run again in development does, makes nothing, and the roles an admin has since changed
 * or retired are never made again.
 */
final readonly class StartingRoleSeeder
{
    /** What the trail names as the cause of the starting roles. */
    public const string CAUSE = 'install:startingRoles';

    /**
     * @param  ConnectionInterface  $database  The transaction the roles are made in.
     * @param  RoleService  $roles  Makes each role.
     * @param  ActorContext  $actors  Sets the system as the actor.
     */
    public function __construct(
        private ConnectionInterface $database,
        private RoleService $roles,
        private ActorContext $actors,
    ) {}

    /**
     * Make the starting roles, if no role was ever made.
     *
     * @return int How many roles were made: all of them, or none.
     */
    public function seed(): int
    {
        $system = new Actor(origin: ActorOrigin::Job, kind: ActorKind::System, credentialKind: CredentialKind::None, requestId: null, cause: self::CAUSE);

        return $this->actors->actingAs($system, fn (): int => $this->database->transaction(function (): int {
            $this->roles->lock();
            if ($this->roles->anyEverMade()) {
                return 0;
            }
            $made = 0;
            foreach (StartingRoles::all() as $definition) {
                $this->roles->create($definition);
                $made++;
            }

            return $made;
        }));
    }
}
