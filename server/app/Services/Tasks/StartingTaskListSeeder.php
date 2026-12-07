<?php

declare(strict_types=1);

namespace App\Services\Tasks;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Listeners\Tasks\MakeStartingTaskLists;
use App\Support\Audit\Actor;

/**
 * Makes a record for each declared task list that has none, given to the roles it starts with (docs/design.md
 * QUE-3, D155), audited as the system's doing at install. Run when a run of migrations ends or finds none
 * to run ({@see MakeStartingTaskLists}), after the starting roles are made, so a fresh install has them and
 * an upgrade makes them once. A task list someone has changed is never touched again.
 */
final readonly class StartingTaskListSeeder
{
    /** What the trail names as the cause of the starting task lists. */
    public const string CAUSE = 'install:startingTaskLists';

    /**
     * @param  TaskListSettings  $settings  Makes each task list's record.
     * @param  ActorContext  $actors  Sets the system as the actor.
     */
    public function __construct(
        private TaskListSettings $settings,
        private ActorContext $actors,
    ) {}

    /**
     * Make the records of the task lists that have none.
     *
     * @return int How many were made.
     */
    public function seed(): int
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);

        return $this->actors->actingAs($system, fn (): int => $this->settings->makeStarting());
    }
}
