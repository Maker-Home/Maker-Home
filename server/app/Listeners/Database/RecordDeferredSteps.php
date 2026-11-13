<?php

declare(strict_types=1);

namespace App\Listeners\Database;

use App\Contracts\HasDeferredSteps;
use App\Services\Database\DeferredStepStore;
use App\Services\Database\RecordedSteps;
use Illuminate\Database\Events\MigrationEnded;

/**
 * When a migration with deferred steps has applied, records its steps in `migration_steps` as waiting
 * and notes it for the command that ran `migrate`, which schedules them.
 *
 * Laravel ends a migration inside the migration's own transaction, so the rows are made with the
 * migration or not at all.
 */
final readonly class RecordDeferredSteps
{
    /**
     * @param  DeferredStepStore  $store  Where the steps are recorded.
     * @param  RecordedSteps  $recorded  What this process recorded.
     */
    public function __construct(
        private DeferredStepStore $store,
        private RecordedSteps $recorded,
    ) {}

    /**
     * Record the steps of a migration that has just applied.
     *
     * @param  MigrationEnded  $event  Laravel's event.
     */
    public function handle(MigrationEnded $event): void
    {
        if ($event->method !== 'up' || $event->name === null || ! $event->migration instanceof HasDeferredSteps) {
            return;
        }
        $this->store->record($event->name, $event->migration->deferredSteps());
        $this->recorded->add($event->name);
    }
}
