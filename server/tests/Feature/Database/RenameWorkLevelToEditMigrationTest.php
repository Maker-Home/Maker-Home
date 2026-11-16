<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\MigrationWindow;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Database\MigratesAnOlderSchema;
use Tests\TestCase;
use Tests\TestRun;

/**
 * The migration that renames the middle level of a role from work to edit
 * (database/migrations/2026_11_16_830101_rename_the_work_level_to_edit.php), run on a database that holds
 * roles at the old value, in the order an upgrade applies them: a scratch database is made from every
 * migration before it, with its starting roles at the old value as such a host held them. Two roles are
 * written in the old shape, one at work in some areas and one with no area at work, the migration is
 * run, then every one after it, and each role is read back. The checks refuse the old value and take the
 * new one, the chain still holds, and the roles table is as a fresh install builds it, which is the
 * run's own database.
 *
 * The old-shaped rows are written with plain statements, inside the window the migrator opens, because
 * no code writes the old value any more.
 */
final class RenameWorkLevelToEditMigrationTest extends TestCase
{
    use MigratesAnOlderSchema;

    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_16_830101_rename_the_work_level_to_edit.php';

    /** @var list<string> The areas, each a column of its level, in the order of the columns. */
    private const array AREAS = ['members', 'money', 'events', 'certifications', 'access', 'messages', 'reports', 'system'];

    public function test_a_database_holding_roles_at_work_reads_back_at_edit(): void
    {
        $fresh = $this->catalog();
        $scratch = TestRun::current()->name.'w';
        $server = $this->lockedServerConnection($scratch);
        $connectionName = DB::getDefaultConnection();
        $setting = "database.connections.{$connectionName}.database";
        $original = config($setting);
        try {
            $server->exec('CREATE DATABASE "'.$scratch.'"');
            config([$setting => $scratch]);
            DB::purge($connectionName);

            $files = $this->migrationFiles();
            $this->migrateAnOlderSchema(array_values(array_filter($files, static fn (string $file): bool => strcmp(basename($file), self::MIGRATION) < 0)));
            $this->writeOldRows();

            $this->migrate([database_path('migrations/'.self::MIGRATION)]);
            $later = array_values(array_filter($files, static fn (string $file): bool => strcmp(basename($file), self::MIGRATION) > 0));
            if ($later !== []) {
                $this->migrate($later);
            }

            $this->assertSame(['manage', 'edit', 'view', 'none', 'none', 'edit', 'view', 'edit'], $this->levelsOf('roleOld000000000000001'), 'Every area held at work is at edit, and the others are left.');
            $this->assertSame(['view', 'manage', 'none', 'view', 'none', 'none', 'manage', 'none'], $this->levelsOf('roleOld000000000000002'), 'A role with no area at work is left.');
            $this->assertSame(0, (int) DB::scalar("SELECT count(*) FROM roles WHERE 'work' IN (".implode(', ', $this->columns()).')'), 'No role is left at work, the starting roles included.');
            $this->assertSame(0, (int) DB::scalar('SELECT count(*) FROM idempotency_keys'));
            $this->assertSame(0, (int) DB::scalar('SELECT count(*) FROM cache'));
            foreach (self::AREAS as $area) {
                $this->assertTrue($this->refusesWork($area), "The check on {$area} refuses the old value.");
            }
            $verdict = $this->app->make(AuditChainVerifier::class)->verify();
            $this->assertNull($verdict->brokenAt, (string) $verdict->reason);
            $this->assertEquals($fresh['roles'] ?? [], $this->catalog()['roles'] ?? [], 'The upgraded roles table is the one a fresh install builds.');
        } finally {
            DB::disconnect($connectionName);
            config([$setting => $original]);
            DB::purge($connectionName);
            $server->exec('DROP DATABASE IF EXISTS "'.$scratch.'" WITH (FORCE)');
        }
    }

    public function test_the_checks_of_a_fresh_install_take_edit_and_refuse_work(): void
    {
        $definitions = array_map(static fn (\stdClass $row): string => (string) $row->definition, DB::select(
            "SELECT pg_get_constraintdef(oid) AS definition FROM pg_constraint WHERE conrelid = 'roles'::regclass AND conname LIKE 'roles\\_%\\_level\\_known' ORDER BY conname",
        ));

        $this->assertCount(count(self::AREAS), $definitions);
        foreach ($definitions as $definition) {
            $this->assertStringContainsString("'edit'::text", $definition);
            $this->assertStringNotContainsString("'work'::text", $definition);
        }
    }

    /**
     * Write two roles in the old shape, and a kept answer and a cached value the migration empties.
     */
    private function writeOldRows(): void
    {
        $this->app->make(MigrationWindow::class)->during(function (): void {
            $now = now()->toDateTimeString();
            $roles = [
                'roleOld000000000000001' => ['manage', 'work', 'view', 'none', 'none', 'work', 'view', 'work'],
                'roleOld000000000000002' => ['view', 'manage', 'none', 'view', 'none', 'none', 'manage', 'none'],
            ];
            foreach ($roles as $publicId => $levels) {
                DB::table('roles')->insert(['public_id' => $publicId, 'name' => 'Sample role '.$publicId, ...array_combine($this->columns(), $levels), 'created_at' => $now, 'updated_at' => $now]);
            }
            DB::table('idempotency_keys')->insert(['caller' => 'someone', 'operation_id' => 'createRole', 'key' => 'k', 'request_fingerprint' => 'f', 'status' => 201, 'body' => '{"levels":{"money":"work"}}', 'created_at' => $now]);
            DB::table('cache')->insert(['key' => 'mh-cache-old-level', 'value' => 'work', 'expiration' => 0]);
        });
    }

    /**
     * The level columns, in the order of the areas.
     *
     * @return list<string>
     */
    private function columns(): array
    {
        return array_map(static fn (string $area): string => $area.'_level', self::AREAS);
    }

    /**
     * A role's levels as stored, in the order of the areas.
     *
     * @param  string  $publicId  The role's public id.
     * @return list<string>
     */
    private function levelsOf(string $publicId): array
    {
        $row = (array) DB::selectOne('SELECT '.implode(', ', $this->columns()).' FROM roles WHERE public_id = ?', [$publicId]);

        return array_map(static fn (string $column): string => (string) $row[$column], $this->columns());
    }

    /**
     * Whether the check on an area's level refuses the old value, tried inside a savepoint that is rolled
     * back.
     *
     * @param  string  $area  The area.
     */
    private function refusesWork(string $area): bool
    {
        return (bool) $this->app->make(MigrationWindow::class)->during(static function () use ($area): bool {
            DB::beginTransaction();
            try {
                DB::update("UPDATE roles SET {$area}_level = 'work' WHERE public_id = 'roleOld000000000000002'");

                return false;
            } catch (QueryException $refused) {
                return str_contains($refused->getMessage(), "roles_{$area}_level_known");
            } finally {
                DB::rollBack();
            }
        });
    }

    /**
     * The schema of the database the default connection is on, by table: its columns, its constraints,
     * its indexes and the sequences it owns, by name, in a fixed order.
     *
     * @return array<string, list<string>>
     */
    private function catalog(): array
    {
        $catalog = [];
        foreach (DB::select(<<<'SQL'
            SELECT table_name AS owner, 'column ' || column_name || ' ' || data_type || ' ' || is_nullable || ' ' || coalesce(column_default, '') AS line
                FROM information_schema.columns WHERE table_schema = 'public'
            UNION ALL SELECT conrelid::regclass::text, 'constraint ' || conname || ' ' || pg_get_constraintdef(oid)
                FROM pg_constraint WHERE connamespace = 'public'::regnamespace AND conrelid <> 0
            UNION ALL SELECT tablename, 'index ' || indexdef FROM pg_indexes WHERE schemaname = 'public'
            UNION ALL SELECT d.refobjid::regclass::text, 'sequence ' || c.relname
                FROM pg_class c JOIN pg_depend d ON d.objid = c.oid AND d.deptype = 'a' AND d.refclassid = 'pg_class'::regclass
                WHERE c.relkind = 'S' AND c.relnamespace = 'public'::regnamespace
            ORDER BY 1, 2
            SQL) as $row) {
            $catalog[(string) $row->owner][] = (string) $row->line;
        }

        return $catalog;
    }

    /**
     * Every migration file of the application, in the order they apply.
     *
     * @return list<string>
     */
    private function migrationFiles(): array
    {
        $files = glob(database_path('migrations/*.php')) ?: [];
        sort($files);

        return $files;
    }

    /**
     * Run some migrations on the default connection, as the mh db commands run them.
     *
     * @param  list<string>  $files  The migrations, by their full paths.
     */
    private function migrate(array $files): void
    {
        $console = $this->app->make(Kernel::class);
        $exitCode = $this->app->make(MigrationWindow::class)->during(static fn (): int => $console->call('migrate', ['--path' => $files, '--realpath' => true, '--force' => true]));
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
