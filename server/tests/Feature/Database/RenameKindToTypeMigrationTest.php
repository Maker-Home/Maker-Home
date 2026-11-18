<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\MigrationWindow;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\Database\MigratesAnOlderSchema;
use Tests\TestCase;
use Tests\TestRun;

/**
 * The migration that renames kind to type and the names of the build's own
 * (database/migrations/2026_11_15_660101_rename_kind_to_type.php), run on a database that holds the old
 * names, in the order an upgrade applies them: a scratch database is made from every migration before
 * it, on the code of today, so the audit trail's entries those migrations write are written under the
 * trail's old names and their deferred steps are recorded under the old column. A row of each stored
 * value the migration rewrites is written in the old shape, the migration is run, then every one after
 * it, and each is read back under the new names. The chain still holds, the entries written under the
 * old names among it, the catalog names the old word nowhere, and every table the migration touches is
 * as a fresh install builds it, which is the run's own database.
 *
 * The old-shaped rows are written with plain statements, inside the window the migrator opens, because
 * no code writes the old shape any more. A second case shows the migration refusing while a job waits,
 * changing nothing.
 */
final class RenameKindToTypeMigrationTest extends TestCase
{
    use MigratesAnOlderSchema;

    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_15_660101_rename_kind_to_type.php';

    /** @var list<string> The tables, by their new names, whose name or columns the migration renames. */
    private const array TOUCHED = [
        'access_records', 'audit_entries', 'audit_sensitive_values', 'backup_runs', 'checkout_attempt_counts', 'checkout_guard_claims',
        'coming_charge_announcements', 'contact_points', 'discount_codes', 'discount_redemptions', 'events', 'hardware', 'import_links',
        'import_unplaced_records', 'imported_documents', 'invoice_adjustments', 'invoice_lines', 'invoices', 'line_type_tax_classes',
        'mailing_lists', 'memberships', 'migration_steps', 'payment_methods', 'plugin_faults', 'process_master_keys', 'queue_item_notes',
        'queue_item_takes', 'recovery_cases', 'role_grants', 'security_events', 'sign_in_address_checks', 'sign_in_links', 'sign_in_sessions',
        'single_purpose_links', 'unmatched_payment_reports', 'integration_keys', 'phone_confirmation_codes', 'key_activity',
        'dispute_events', 'scheduler_runs',
    ];

    /** @var list<string> The indexes deferred steps build, which a migration alone does not: left out of the comparison. */
    private const array DEFERRED_INDEXES = ['audit_entries_changes_index', 'audit_sensitive_values_audit_entry_id_index', 'security_events_subject_key_index', 'access_records_checked_at_id_index'];

    public function test_a_database_holding_the_old_names_reads_back_under_the_new_ones(): void
    {
        $fresh = $this->catalog();
        $scratch = TestRun::current()->name.'k';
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
            $this->assertTrue(DB::getSchemaBuilder()->hasColumn('audit_entries', 'kind'), 'The scratch database holds the old names.');
            $this->assertTrue(DB::getSchemaBuilder()->hasTable('line_kind_tax_classes'));
            $entries = (int) DB::scalar('SELECT count(*) FROM audit_entries');
            $last = (int) DB::scalar('SELECT coalesce(max(id), 0) FROM audit_entries');
            $this->assertGreaterThan(0, $entries, 'The earlier migrations wrote entries, under the trail\'s old names.');
            $this->writeOldRows();

            $this->migrate([database_path('migrations/'.self::MIGRATION)]);
            $later = array_values(array_filter($files, static fn (string $file): bool => strcmp(basename($file), self::MIGRATION) > 0));
            if ($later !== []) {
                $this->migrate($later);
            }

            $this->assertSame($entries, (int) DB::scalar('SELECT count(*) FROM audit_entries WHERE id <= ? AND type IS NOT NULL AND actor_type IS NOT NULL AND credential_type IS NOT NULL', [$last]), 'Every entry written before reads under the new names; a later migration may write its own.');
            $this->assertSame(['type' => 'hardware', 'firstParty' => false], json_decode((string) DB::scalar("SELECT facts FROM hook_outbox WHERE public_id = 'hookOldShape0000000001'"), true));
            $this->assertSame(['kind' => 'other'], json_decode((string) DB::scalar("SELECT facts FROM hook_outbox WHERE public_id = 'hookOtherName000000001'"), true), 'Another hook\'s facts are left.');
            $payload = (string) DB::scalar("SELECT payload FROM failed_jobs WHERE uuid = 'failed-old-shape'");
            $this->assertStringContainsString('"mhJob":{"id":"Job0000000000000000001","type":"sendKeySummaries"', $payload);
            $this->assertStringContainsString('"kind":"left as it was"', $payload, 'Only the block\'s own key is rewritten.');
            $this->assertSame(0, (int) DB::scalar('SELECT count(*) FROM idempotency_keys'));
            $this->assertSame(0, (int) DB::scalar('SELECT count(*) FROM cache'));
            $this->assertSame([], $this->namesHoldingTheOldWord(), 'The catalog names the old word nowhere.');
            $verdict = $this->app->make(AuditChainVerifier::class)->verify();
            $this->assertNull($verdict->brokenAt, (string) $verdict->reason);
            $upgraded = $this->catalog();
            $touched = array_flip(self::TOUCHED);
            $this->assertEquals($this->withoutDeferred(array_intersect_key($fresh, $touched)), $this->withoutDeferred(array_intersect_key($upgraded, $touched)), 'The upgraded schema is the one a fresh install builds.');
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
            $this->assertTrue(DB::getSchemaBuilder()->hasColumn('audit_entries', 'type'));
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Write one row of each stored value the migration rewrites or empties, in the old shape.
     */
    private function writeOldRows(): void
    {
        $this->app->make(MigrationWindow::class)->during(static function (): void {
            $now = now()->toDateTimeString();
            foreach ([['hookOldShape0000000001', 'integrationKey.created', '{"kind": "hardware", "firstParty": false}'], ['hookOtherName000000001', 'person.changed', '{"kind": "other"}']] as [$id, $name, $facts]) {
                DB::table('hook_outbox')->insert(['public_id' => $id, 'name' => $name, 'version' => 1, 'happened_at' => $now, 'ids' => '{}', 'changed_fields' => '[]', 'facts' => $facts, 'created_at' => $now]);
            }
            DB::table('failed_jobs')->insert([
                'uuid' => 'failed-old-shape', 'connection' => 'database', 'queue' => 'default', 'exception' => 'It failed.', 'failed_at' => $now,
                'payload' => '{"displayName":"Work","mhJob":{"id":"Job0000000000000000001","kind":"sendKeySummaries","requestId":null},"data":{"kind":"left as it was"}}',
            ]);
            DB::table('idempotency_keys')->insert(['caller' => 'someone', 'operation_id' => 'makeHardware', 'key' => 'k', 'request_fingerprint' => 'f', 'status' => 201, 'body' => '{"kind":"reader"}', 'created_at' => $now]);
            DB::table('cache')->insert(['key' => 'mh-cache-old-shape', 'value' => 'kind', 'expiration' => 0]);
        });
    }

    /**
     * The names of the catalog that hold the old word, PostgreSQL's own `relkind` aside.
     *
     * @return list<string>
     */
    private function namesHoldingTheOldWord(): array
    {
        return array_values(array_map(static fn (\stdClass $row): string => (string) $row->name, DB::select(<<<'SQL'
            SELECT c.relname AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relname ILIKE '%kind%'
            UNION ALL SELECT conname FROM pg_constraint WHERE connamespace = 'public'::regnamespace AND conname ILIKE '%kind%'
            UNION ALL SELECT table_name || '.' || column_name FROM information_schema.columns WHERE table_schema = 'public' AND column_name ILIKE '%kind%'
            SQL)));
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
     * A catalog without the indexes deferred steps build.
     *
     * @param  array<string, list<string>>  $catalog  The catalog, by table.
     * @return array<string, list<string>>
     */
    private function withoutDeferred(array $catalog): array
    {
        return array_map(static fn (array $lines): array => array_values(array_filter($lines, static function (string $line): bool {
            foreach (self::DEFERRED_INDEXES as $index) {
                if (str_contains($line, ' INDEX '.$index.' ')) {
                    return false;
                }
            }

            return true;
        })), $catalog);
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
