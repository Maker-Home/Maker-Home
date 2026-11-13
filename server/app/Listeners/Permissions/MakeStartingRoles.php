<?php

declare(strict_types=1);

namespace App\Listeners\Permissions;

use App\Services\Permissions\StartingRoleSeeder;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;

/**
 * When a run of migrations has ended, or found none to run, makes the starting roles where no role was
 * ever made (docs/design.md PRM-3): so an install has them, from the migrations or from a base file, and
 * each is made with the schema every migration has made. A run that only shows what it would do, or
 * that goes down, makes nothing.
 */
final readonly class MakeStartingRoles
{
    /**
     * @param  StartingRoleSeeder  $seeder  Makes them.
     */
    public function __construct(private StartingRoleSeeder $seeder) {}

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
        $this->seeder->makeIfNone();
    }
}
