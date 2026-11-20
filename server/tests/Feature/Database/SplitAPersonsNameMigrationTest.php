<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\MigrationWindow;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;
use Tests\Support\Database\MigratesAnOlderSchema;
use Tests\TestCase;
use Tests\TestRun;

/**
 * The migration that splits a person's name in two (database/migrations/2026_11_18_482101_split_a_persons_name.php,
 * docs/design.md MEM-13, OPS-11), run on a database that holds people: a scratch database is made from
 * every migration before it, on the code of today, and holds a person, a person merged into them, a saved
 * view, a schedule and a run of the people's report in the order `-name`, the run's kept rows with a cell
 * `name`, a view of another report in an
 * order named `name`, hooks about a person waiting and fanned out, and kept answers of createPerson, of
 * recordIdentityCheck and of another operation, each in the old shape. The migration is run, and each
 * person's display name and legal name are the name they had; the people's report's orders say
 * `-displayName`, the other report's is as it was; the run's kept rows, of its period and of the one
 * before, hold `displayName` and `legalName` where they held `name`; the waiting hook lists `displayName` and `legalName`
 * where it listed `name`, and the fanned-out one is as it was; the kept answers of the two operations are
 * gone and the other's is there; and the trail holds one new entry, the rename's, as the system's doing,
 * and no entry written before differs. Its body run once more writes no second entry and changes nothing.
 * The chain still holds.
 *
 * The old-shaped rows are written with plain statements, inside the window the migrator opens, because no
 * code writes the old shape any more. A second case shows the migration refusing while a job waits.
 *
 * Its test that takes seconds is in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class SplitAPersonsNameMigrationTest extends TestCase
{
    use MigratesAnOlderSchema;

    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_18_482101_split_a_persons_name.php';

    /** A run's kept result, in the old shape: a row of the period and one of the period before. */
    private const string OLD_RESULT = '{"rows":[{"p":"PersonOldShape00000001","c":{"name":"Sample Kept Person","email":null}}],"truncated":false,"previous":[{"p":null,"c":{"name":"Sample Merged Person","email":"x@example.org"}}],"money":{},"previousMoney":null}';

    #[Group('slow')]
    public function test_a_database_holding_people_reads_back_both_names_with_the_orders_and_hooks_rewritten_and_one_entry(): void
    {
        $scratch = TestRun::current()->name.'n';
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
            $this->assertTrue(DB::getSchemaBuilder()->hasColumn('people', 'name'), 'The scratch database holds the old name.');
            $ids = $this->writeOldRows();
            $entries = DB::select('SELECT * FROM audit_entries ORDER BY id');
            $last = (int) (end($entries)->id ?? 0);

            $this->migrate([database_path('migrations/'.self::MIGRATION)]);

            $this->assertFalse(DB::getSchemaBuilder()->hasColumn('people', 'name'));
            foreach (['kept' => 'Sample Kept Person', 'merged' => 'Sample Merged Person'] as $which => $name) {
                $this->assertSame([$name, $name], array_values((array) DB::table('people')->where('id', $ids[$which])->first(['display_name', 'legal_name'])), "The {$which} person's two names are the name they had.");
            }
            $nullable = DB::table('information_schema.columns')->where('table_name', 'people')->where('column_name', 'legal_name')->value('is_nullable');
            $this->assertSame('NO', $nullable, 'The legal name is required.');

            $this->assertSame(['-displayName', 'displayName'], [DB::table('saved_views')->where('id', $ids['view'])->value('sort'), DB::table('saved_views')->where('id', $ids['view'])->value('group_by')]);
            $this->assertSame('-displayName', DB::table('report_schedules')->where('id', $ids['schedule'])->value('sort'));
            $this->assertSame('-displayName', DB::table('report_runs')->where('id', $ids['run'])->value('sort'));
            $this->assertSame('name', DB::table('saved_views')->where('id', $ids['otherView'])->value('sort'), 'Another report\'s order keeps its name.');
            $result = json_decode((string) DB::table('report_runs')->where('id', $ids['run'])->value('result'), true);
            $this->assertEquals(['email' => null, 'displayName' => 'Sample Kept Person', 'legalName' => 'Sample Kept Person'], ApiTestCase::withoutTags($result['rows'][0]['c']), 'A kept row\'s name is both names.');
            $this->assertEquals(['email' => 'x@example.org', 'displayName' => 'Sample Merged Person', 'legalName' => 'Sample Merged Person'], ApiTestCase::withoutTags($result['previous'][0]['c']), 'So is a row of the period before.');
            $this->assertSame('PersonOldShape00000001', $result['rows'][0]['p']);
            $this->assertSame(['displayName', 'legalName', 'email'], json_decode((string) DB::table('hook_outbox')->where('id', $ids['waiting'])->value('changed_fields'), true));
            $this->assertSame(['name'], json_decode((string) DB::table('hook_outbox')->where('id', $ids['fannedOut'])->value('changed_fields'), true), 'A hook already fanned out keeps what it was written with.');
            $this->assertSame(['readEvent'], DB::table('idempotency_keys')->whereIn('key', ['kept-create', 'kept-check', 'kept-other'])->pluck('operation_id')->all(), 'The other operation\'s kept answer is still there.');

            $new = DB::select('SELECT * FROM audit_entries WHERE id > ? ORDER BY id', [$last]);
            $this->assertCount(1, $new, 'The rename writes one entry.');
            $entry = $new[0];
            $this->assertSame(['change', 'updated', 'system', 'migration:splitAPersonsName', 'databaseMigration', '2026_11_18_482101_split_a_persons_name'], [$entry->type, $entry->action, $entry->actor_type, $entry->cause, $entry->record_type, $entry->record_public_id]);
            $named = [];
            foreach (json_decode((string) $entry->changes, true) as $change) {
                $named[$change['before']] = $change['after'];
            }
            $this->assertSame(['people.name' => 'people.display_name', 'name' => 'displayName', 'changePersonName' => 'setPersonLegalName', '-name' => '-displayName'], ApiTestCase::withoutTags(array_intersect_key($named, ['people.name' => true, 'name' => true, 'changePersonName' => true, '-name' => true])));
            $this->assertEquals($entries, DB::select('SELECT * FROM audit_entries WHERE id <= ? ORDER BY id', [$last]), 'No entry written before differs.');

            $before = DB::select('SELECT id, display_name, legal_name, updated_at FROM people ORDER BY id');
            $resultBefore = DB::table('report_runs')->where('id', $ids['run'])->value('result');
            DB::transaction(static function (): void {
                app(MigrationWindow::class)->during(static function (): void {
                    (require database_path('migrations/'.self::MIGRATION))->up();
                });
            });
            $this->assertSame(1, DB::table('audit_entries')->where('id', '>', $last)->count(), 'Run again, it writes no second entry.');
            $this->assertEquals($before, DB::select('SELECT id, display_name, legal_name, updated_at FROM people ORDER BY id'), 'Run again, it changes nobody.');
            $this->assertSame($resultBefore, DB::table('report_runs')->where('id', $ids['run'])->value('result'), 'Run again, it leaves the kept rows as they are.');

            $later = array_values(array_filter($files, static fn (string $file): bool => strcmp(basename($file), self::MIGRATION) > 0));
            if ($later !== []) {
                $this->migrate($later);
            }
            $verdict = $this->app->make(AuditChainVerifier::class)->verify();
            $this->assertNull($verdict->brokenAt, (string) $verdict->reason);
        } finally {
            DB::disconnect($connectionName);
            config([$setting => $original]);
            DB::purge($connectionName);
            $server->exec('DROP DATABASE IF EXISTS "'.$scratch.'" WITH (FORCE)');
        }
    }

    public function test_it_refuses_while_a_job_waits_and_changes_nothing(): void
    {
        $window = $this->app->make(MigrationWindow::class);
        DB::beginTransaction();
        try {
            $waiting = (int) DB::scalar('SELECT count(*) FROM jobs') + 1;
            $window->during(static function (): void {
                DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{"displayName":"Work"}', 'attempts' => 0, 'available_at' => 0, 'created_at' => 0]);
            });
            try {
                $window->during(static function (): void {
                    (require database_path('migrations/'.self::MIGRATION))->up();
                });
                $this->fail('The migration ran with a job waiting.');
            } catch (\RuntimeException $refused) {
                $this->assertStringContainsString("holds {$waiting} job(s)", $refused->getMessage());
            }
            $this->assertTrue(DB::getSchemaBuilder()->hasColumn('people', 'display_name'));
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Write a person and one merged into them, the people's report's view, schedule and run in the order
     * `-name`, another report's view, two hooks and three kept answers, in the old shape.
     *
     * @return array<string, int> The row keys written, by what they are.
     */
    private function writeOldRows(): array
    {
        return $this->app->make(MigrationWindow::class)->during(static function (): array {
            $now = now()->toDateTimeString();
            $kept = DB::table('people')->insertGetId(['public_id' => 'PersonOldShape00000001', 'name' => 'Sample Kept Person', 'created_at' => $now, 'updated_at' => $now]);
            $merged = DB::table('people')->insertGetId(['public_id' => 'PersonOldShape00000002', 'name' => 'Sample Merged Person', 'merged_into_person_id' => $kept, 'created_at' => $now, 'updated_at' => $now]);
            $view = DB::table('saved_views')->insertGetId(['public_id' => 'ViewOldShape0000000001', 'person_id' => $kept, 'report_key' => 'peopleList', 'name' => 'Last first', 'group_by' => 'name', 'parameters' => '{}', 'sort' => '-name', 'shared' => true, 'created_at' => $now, 'updated_at' => $now]);
            $otherView = DB::table('saved_views')->insertGetId(['public_id' => 'ViewOldShape0000000002', 'person_id' => $kept, 'report_key' => 'itemsExpiringSoon', 'name' => 'By name', 'parameters' => '{}', 'sort' => 'name', 'shared' => true, 'created_at' => $now, 'updated_at' => $now]);
            $schedule = DB::table('report_schedules')->insertGetId(['public_id' => 'ScheduleOldShape000001', 'report_key' => 'peopleList', 'made_by_person_id' => $kept, 'frequency' => 'weekly', 'place_plugin' => 'Chat', 'place' => 'somewhere', 'parameters' => '{}', 'sort' => '-name', 'created_at' => $now, 'updated_at' => $now]);
            $run = DB::table('report_runs')->insertGetId(['public_id' => 'RunOldShape00000000001', 'report_key' => 'peopleList', 'person_id' => $kept, 'state' => 'done', 'from_day' => '2000-01-01', 'to_day' => '2000-01-01', 'at' => $now, 'compare_previous' => false, 'parameters' => '{}', 'sort' => '-name', 'result' => self::OLD_RESULT, 'created_at' => $now]);
            $hook = static fn (string $id, string $changed, ?string $fannedOut): int => DB::table('hook_outbox')->insertGetId([
                'public_id' => $id, 'name' => 'person.updated', 'version' => 1, 'happened_at' => $now, 'ids' => '{"personId":"PersonOldShape00000001"}',
                'changed_fields' => $changed, 'facts' => '{}', 'fanned_out_at' => $fannedOut, 'created_at' => $now,
            ]);
            $waiting = $hook('HookOldShape0000000001', '["name", "email"]', null);
            $fannedOut = $hook('HookOldShape0000000002', '["name"]', $now);
            foreach ([['kept-create', 'createPerson'], ['kept-check', 'recordIdentityCheck'], ['kept-other', 'readEvent']] as [$keyText, $operation]) {
                DB::table('idempotency_keys')->insert(['caller' => 'person:PersonOldShape00000001', 'operation_id' => $operation, 'key' => $keyText, 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{}', 'created_at' => $now]);
            }

            return ['kept' => $kept, 'merged' => $merged, 'view' => $view, 'otherView' => $otherView, 'schedule' => $schedule, 'run' => $run, 'waiting' => $waiting, 'fannedOut' => $fannedOut];
        });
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
