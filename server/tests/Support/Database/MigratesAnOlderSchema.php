<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use App\Services\Audit\MigrationWindow;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Runs the migrations before a given one on a scratch database, so a test of a migration starts from the
 * database a host held when that migration was new.
 *
 * The end of a run makes the starting roles and queues from the code as it is now. The code stores the
 * middle level of a role as edit, which the checks of the roles table refused until the migration that
 * renamed the level from work (2026_11_16_830101). So where the run stops before that migration, the end
 * of the run is held back, the checks are dropped while the starting roles and queues are made, and the
 * level is then stored as such a host stored it, under the checks it had.
 */
trait MigratesAnOlderSchema
{
    /** @var list<string> The areas, each a column of a role's level. */
    private const array LEVEL_AREAS = ['members', 'money', 'events', 'certifications', 'access', 'messages', 'reports', 'system'];

    /**
     * Run some migrations on the default connection, as the mh db commands run them, and make what the end
     * of a run makes in the shape the schema they leave holds.
     *
     * @param  list<string>  $files  The migrations, by their full paths, in the order they apply.
     */
    private function migrateAnOlderSchema(array $files): void
    {
        $window = $this->app->make(MigrationWindow::class);
        $console = $this->app->make(Kernel::class);
        $events = $this->app->make(Dispatcher::class);
        Event::fake([MigrationsEnded::class]);
        try {
            $exitCode = $window->during(static fn (): int => $console->call('migrate', ['--path' => $files, '--realpath' => true, '--force' => true]));
        } finally {
            Event::swap($events);
            Model::setEventDispatcher($events);
        }
        $this->assertSame(0, $exitCode, $console->output());

        $window->during(static function () use ($events): void {
            $beforeTheEditLevel = DB::getSchemaBuilder()->hasTable('roles')
                && ! str_contains((string) DB::scalar("SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = 'roles_members_level_known'"), "'edit'");
            if (! $beforeTheEditLevel) {
                $events->dispatch(new MigrationsEnded('up'));

                return;
            }
            foreach (self::LEVEL_AREAS as $area) {
                DB::statement("ALTER TABLE roles DROP CONSTRAINT roles_{$area}_level_known");
            }
            $events->dispatch(new MigrationsEnded('up'));
            foreach (self::LEVEL_AREAS as $area) {
                DB::update("UPDATE roles SET {$area}_level = 'work' WHERE {$area}_level = 'edit'");
                DB::statement("ALTER TABLE roles ADD CONSTRAINT roles_{$area}_level_known CHECK ({$area}_level IN ('none', 'view', 'work', 'manage'))");
            }
        });
    }
}
