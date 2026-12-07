<?php

declare(strict_types=1);

namespace App\Listeners\Tasks;

use App\Services\Tasks\StartingTaskListSeeder;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;

/**
 * When a run of migrations has ended, or found none to run, makes the record of each declared task list that
 * has none (docs/design.md QUE-3): after the permissions part has made the starting roles at that same
 * moment, so each task list is given the roles it starts with. A run that only shows what it would do, or
 * that goes down, makes nothing.
 */
final readonly class MakeStartingTaskLists
{
    /**
     * @param  StartingTaskListSeeder  $seeder  Makes them.
     */
    public function __construct(private StartingTaskListSeeder $seeder) {}

    /**
     * Make them, unless the run was only shown.
     *
     * @param  MigrationsEnded|NoPendingMigrations  $event  Laravel's event.
     */
    public function handle(MigrationsEnded|NoPendingMigrations $event): void
    {
        if ($event->method !== 'up' || ($event instanceof MigrationsEnded && ($event->options['pretend'] ?? false) === true)) {
            return;
        }
        $this->seeder->seed();
    }
}
