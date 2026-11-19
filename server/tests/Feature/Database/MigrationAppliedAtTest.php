<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Contracts\SettingsReader;
use App\Services\Audit\MigrationWindow;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;
use Tests\TestRun;

/**
 * The record of migrations keeps when each one applied (database/migrations/2026_11_19_499101_record_when_each_migration_applied.php,
 * docs/design.md ADM-17, OPS-11): an upgrade writes the moment on the clock it is given and `mh db status`
 * prints it in the organization's time zone, and a migration applied before the record kept moments has none and prints none. On a
 * database whose record has no column for the moment yet, migrations still apply and the status still
 * reads, and the migration that adds the column is recorded with a moment of its own.
 */
final class MigrationAppliedAtTest extends TestCase
{
    /** The test's own migration, which changes nothing. */
    private const string MIGRATION = '0002_01_01_000040_records_when_it_applied';

    public function test_an_upgrade_records_when_each_migration_applied_and_the_status_prints_it(): void
    {
        $now = CarbonImmutable::now()->startOfSecond()->subMinutes(7);
        $this->travelTo($now);

        [$exitCode, $output] = $this->runCommand('mh:db:upgrade', ['--path' => [__DIR__.'/migrations/appliedAt']]);

        $this->assertSame(0, $exitCode, $output);
        $at = DB::table('migrations')->where('migration', self::MIGRATION)->value('applied_at');
        $this->assertIsString($at);
        $this->assertSame($now->getTimestamp(), new \DateTimeImmutable($at)->getTimestamp());
        $this->assertNull(DB::table('migrations')->where('migration', '0001_01_01_000001_create_migration_steps_table')->value('applied_at'), 'A migration applied before the column has no moment.');
        $this->assertNotNull(DB::table('migrations')->where('migration', '2026_11_19_499101_record_when_each_migration_applied')->value('applied_at'), 'The migration that adds the column has a moment of its own.');

        [, $status] = $this->runCommand('mh:db:status', ['--path' => [__DIR__.'/migrations/appliedAt']]);
        $zone = new \DateTimeZone($this->app->make(SettingsReader::class)->text(SystemSettings::ORGANIZATION_TIME_ZONE));
        $this->assertMatchesRegularExpression('/\| '.self::MIGRATION.' +\| applied +\| '.preg_quote($now->setTimezone($zone)->format('Y-m-d H:i:sP'), '/').' \|/', $status, 'The moment is printed in the organization\'s time zone.');
        $this->assertMatchesRegularExpression('/\| 0001_01_01_000001_create_migration_steps_table +\| applied +\| +\|/', $status);
    }

    public function test_migrations_apply_and_the_status_reads_before_the_record_keeps_moments(): void
    {
        $scratch = TestRun::current()->name.'ma';
        $server = $this->lockedServerConnection($scratch);
        $connectionName = DB::getDefaultConnection();
        $setting = "database.connections.{$connectionName}.database";
        $original = config($setting);
        try {
            $server->exec('CREATE DATABASE "'.$scratch.'"');
            config([$setting => $scratch]);
            DB::purge($connectionName);

            $this->migrate(['0001_01_01_000000_create_framework_tables', '0001_01_01_000001_create_migration_steps_table']);
            $this->assertFalse(DB::getSchemaBuilder()->hasColumn('migrations', 'applied_at'));
            [$exitCode, $status] = $this->runCommand('mh:db:status');
            $this->assertSame(0, $exitCode, $status);
            $this->assertMatchesRegularExpression('/\| 0001_01_01_000001_create_migration_steps_table +\| applied +\| +\|/', $status);

            $this->migrate(['2026_11_19_499101_record_when_each_migration_applied']);
            $this->assertSame(
                [null, null],
                DB::table('migrations')->whereIn('migration', ['0001_01_01_000000_create_framework_tables', '0001_01_01_000001_create_migration_steps_table'])->pluck('applied_at')->all(),
            );
            $this->assertNotNull(DB::table('migrations')->where('migration', '2026_11_19_499101_record_when_each_migration_applied')->value('applied_at'));
        } finally {
            DB::disconnect($connectionName);
            config([$setting => $original]);
            DB::purge($connectionName);
            $server->exec('DROP DATABASE IF EXISTS "'.$scratch.'" WITH (FORCE)');
        }
    }

    /**
     * Apply some of the application's migrations on the default connection, as the mh db commands run
     * them, without the end of a run, which makes rows in tables these migrations do not make.
     *
     * @param  list<string>  $names  The migrations, by name, in the order they apply.
     */
    private function migrate(array $names): void
    {
        $files = array_map(static fn (string $name): string => database_path('migrations/'.$name.'.php'), $names);
        $console = $this->app->make(Kernel::class);
        $events = $this->app->make(Dispatcher::class);
        Event::fake([MigrationsEnded::class]);
        try {
            $exitCode = $this->app->make(MigrationWindow::class)->during(static fn (): int => $console->call('migrate', ['--path' => $files, '--realpath' => true, '--force' => true]));
        } finally {
            Event::swap($events);
            Model::setEventDispatcher($events);
        }
        $this->assertSame(0, $exitCode, $console->output());
    }

    /**
     * A connection to the database server itself, holding a lock on a scratch database's name for as long
     * as it is open, so no other run takes the name.
     *
     * @param  string  $name  The scratch database's name.
     */
    private function lockedServerConnection(string $name): \PDO
    {
        $connection = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname=postgres',
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $connection->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$name]);

        return $connection;
    }
}
