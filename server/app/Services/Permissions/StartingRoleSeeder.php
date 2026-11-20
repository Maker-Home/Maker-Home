<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Support\Audit\Actor;
use App\Support\Permissions\StartingRoles;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * Makes the starting roles (docs/design.md PRM-3) as ordinary roles through {@see RoleService}, audited
 * as the system's doing at install, each with the key it is found by afterwards (R108).
 *
 * They are made after every migration has run, by the permissions part's listener for the end of a run
 * of migrations, and not by a migration: so they are made with the schema as it is now, whatever later
 * migrations added, and a fresh install from a base file, which has the tables and no migration left to
 * run, has them too. They are made only into a system that has never had a role, under the roles' lock,
 * so making them again makes nothing, and the roles an admin has since changed or retired are never made
 * again.
 */
final readonly class StartingRoleSeeder
{
    /** What the trail names as the cause of the starting roles. */
    public const string CAUSE = 'install:startingRoles';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction the roles are made in. Its default connection is asked at each call.
     * @param  RoleService  $roles  Makes each role.
     * @param  ActorContext  $actors  Sets the system as the actor.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private RoleService $roles,
        private ActorContext $actors,
        private LoggerInterface $log,
    ) {}

    /**
     * Make the starting roles, if no role was ever made.
     *
     * @return int How many roles were made: all of them, or none.
     */
    public function makeIfNone(): int
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);

        return $this->actors->actingAs($system, fn (): int => $this->connections->connection()->transaction(function (): int {
            $this->roles->lock();
            if ($this->roles->anyEverMade()) {
                return 0;
            }
            $made = 0;
            foreach (StartingRoles::all() as $definition) {
                $role = $this->roles->create($definition);
                $role->starting_key = StartingRoles::keyOf($definition->name);
                $role->save();
                $made++;
            }

            return $made;
        }));
    }

    /**
     * What the migration that once made the starting roles calls: it makes none and says so in the log,
     * now that they are made after every migration ({@see makeIfNone()}). An applied migration is never
     * edited, so it keeps its call.
     *
     * @return int How many roles were made: none.
     */
    public function seed(): int
    {
        $this->log->debug('The starting roles are made once every migration has run.');

        return 0;
    }
}
