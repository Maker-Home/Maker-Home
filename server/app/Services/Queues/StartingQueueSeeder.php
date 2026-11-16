<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Listeners\Queues\MakeStartingQueues;
use App\Support\Audit\Actor;

/**
 * Makes a record for each declared queue that has none, given to the roles it starts with (docs/design.md
 * QUE-3, D155), audited as the system's doing at install. Run when a run of migrations ends or finds none
 * to run ({@see MakeStartingQueues}), after the starting roles are made, so a fresh install has them and
 * an upgrade makes them once. A queue someone has changed is never touched again.
 */
final readonly class StartingQueueSeeder
{
    /** What the trail names as the cause of the starting queues. */
    public const string CAUSE = 'install:startingQueues';

    /**
     * @param  QueueSettings  $settings  Makes each queue's record.
     * @param  ActorContext  $actors  Sets the system as the actor.
     */
    public function __construct(
        private QueueSettings $settings,
        private ActorContext $actors,
    ) {}

    /**
     * Make the records of the queues that have none.
     *
     * @return int How many were made.
     */
    public function seed(): int
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);

        return $this->actors->actingAs($system, fn (): int => $this->settings->makeStarting());
    }
}
