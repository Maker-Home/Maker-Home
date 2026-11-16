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
 * The migration that renames fresh proof to reauthentication
 * (database/migrations/2026_11_15_670101_rename_to_reauthentication.php), run on a database that holds
 * the old names, in the order an upgrade applies them: a scratch database is made from every migration
 * before it. A row of each stored value the migration rewrites is written in the old shape, beside one
 * that must be left, the migration is run, then every one after it, and each is read back under the new
 * names. The chain still holds, the catalog names the old words nowhere, and every table the migration
 * touches is as a fresh install builds it, which is the run's own database.
 *
 * The old-shaped rows are written with plain statements, inside the window the migrator opens, because
 * no code writes the old shape any more. A second case shows the migration refusing while a job waits,
 * changing nothing.
 */
final class RenameToReauthenticationMigrationTest extends TestCase
{
    use MigratesAnOlderSchema;

    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_15_670101_rename_to_reauthentication.php';

    /** @var list<string> The tables, by their new names, whose name or columns the migration renames. */
    private const array TOUCHED = ['reauthentications', 'reauthentication_uses', 'sign_in_links'];

    /** @var array<string, string> The notification keys, old to new. */
    private const array NOTIFICATIONS = [
        'signIn.freshProofLink' => 'signIn.reauthenticationLink',
        'signIn.securityProofLink' => 'signIn.securityReauthenticationLink',
    ];

    public function test_a_database_holding_the_old_names_reads_back_under_the_new_ones(): void
    {
        $fresh = $this->catalog();
        $scratch = TestRun::current()->name.'r';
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
            $this->assertTrue(DB::getSchemaBuilder()->hasTable('fresh_proofs'), 'The scratch database holds the old names.');
            $this->writeOldRows();

            $this->migrate([database_path('migrations/'.self::MIGRATION)]);
            $later = array_values(array_filter($files, static fn (string $file): bool => strcmp(basename($file), self::MIGRATION) > 0));
            if ($later !== []) {
                $this->migrate($later);
            }

            $this->assertSame(
                ['oneCallReauthenticationSeconds', 'reauthenticationLinkSeconds', 'reauthenticationRequestSeconds', 'reauthenticationSeconds', 'signInTokenSeconds'],
                array_map(static fn (\stdClass $row): string => (string) $row->name, DB::select("SELECT name FROM settings WHERE public_id LIKE 'settingOld%' ORDER BY name")),
                'The four settings are renamed and another is left.',
            );
            foreach (['messages', 'notification_wordings', 'notification_shared_places', 'notification_preferences'] as $table) {
                $this->assertSame(
                    ['signIn.reauthenticationLink', 'signIn.securityReauthenticationLink', 'signIn.signInLink'],
                    array_map(static fn (\stdClass $row): string => (string) $row->notification_key, DB::select("SELECT notification_key FROM {$table} WHERE public_id LIKE 'old%' ORDER BY notification_key")),
                    "The two keys are rewritten in {$table}, and another is left.",
                );
            }
            $this->assertSame(
                ['reauthentication', 'securityReauthentication', 'signIn'],
                array_map(static fn (\stdClass $row): string => (string) $row->type, DB::select("SELECT type FROM sign_in_links WHERE public_id LIKE 'linkOld%' ORDER BY type")),
            );
            $this->assertNotNull(DB::scalar("SELECT reauthentication_id FROM sign_in_links WHERE public_id = 'linkOld000000000000001'"), 'A link keeps the reauthentication it was sent for.');
            $this->assertSame(1, (int) DB::scalar("SELECT count(*) FROM reauthentication_uses u JOIN reauthentications r ON r.id = u.reauthentication_id WHERE r.public_id = 'proofOld00000000000001'"));
            $this->assertSame(
                ['https://frontend.example.org/signIn/return', 'https://frontend.example.org/reauthentication/return', 'https://frontend.example.org:8191/reauthentication/return', 'https://app.example.org/deep/freshProof/return'],
                json_decode((string) DB::scalar("SELECT redirect_uris FROM oauth_clients WHERE public_id = 'clientOld0000000000001'"), true),
                'A return address on a host\'s own old path, with its slashes plain or escaped, comes to the new path, and one deeper is left.',
            );
            $this->assertSame(0, (int) DB::scalar('SELECT count(*) FROM idempotency_keys'));
            $this->assertSame(0, (int) DB::scalar('SELECT count(*) FROM cache'));
            $this->assertSame([], $this->namesHoldingTheOldWords(), 'The catalog names the old words nowhere.');
            $verdict = $this->app->make(AuditChainVerifier::class)->verify();
            $this->assertNull($verdict->brokenAt, (string) $verdict->reason);
            $touched = array_flip(self::TOUCHED);
            $this->assertEquals(array_intersect_key($fresh, $touched), array_intersect_key($this->catalog(), $touched), 'The upgraded schema is the one a fresh install builds.');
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
            $this->assertTrue(DB::getSchemaBuilder()->hasTable('reauthentications'));
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Write one row of each stored value the migration rewrites or empties, in the old shape, and one
     * beside it that it must leave.
     */
    private function writeOldRows(): void
    {
        $this->app->make(MigrationWindow::class)->during(static function (): void {
            $now = now()->toDateTimeString();
            foreach (['freshProofSeconds', 'freshProofRequestSeconds', 'freshProofLinkSeconds', 'oneCallProofSeconds', 'signInTokenSeconds'] as $index => $name) {
                DB::table('settings')->insert(['public_id' => 'settingOld'.str_pad((string) $index, 12, '0', STR_PAD_LEFT), 'name' => $name, 'value' => '600', 'created_at' => $now, 'updated_at' => $now]);
            }
            $person = DB::table('people')->insertGetId(['public_id' => 'personOld0000000000001', 'name' => 'Sample Person', 'created_at' => $now, 'updated_at' => $now]);
            $plugin = DB::table('plugins')->insertGetId(['public_id' => 'pluginOld0000000000001', 'name' => 'samplePlugin', 'state' => 'enabled', 'created_at' => $now, 'updated_at' => $now]);
            foreach ([...array_keys(self::NOTIFICATIONS), 'signIn.signInLink'] as $index => $key) {
                $id = 'old'.$index.str_repeat('0', 18);
                DB::table('messages')->insert(['public_id' => $id, 'person_id' => $person, 'notification_key' => $key, 'channel' => 'email', 'address' => 'someone@example.org', 'state' => 'sent', 'state_changed_at' => $now, 'parameters' => '{}', 'dedupe_key' => $id, 'test' => false, 'created_at' => $now, 'updated_at' => $now]);
                DB::table('notification_wordings')->insert(['public_id' => $id, 'notification_key' => $key, 'version' => 'short', 'body' => 'Words.', 'created_at' => $now, 'updated_at' => $now]);
                DB::table('notification_shared_places')->insert(['public_id' => $id, 'notification_key' => $key, 'plugin_id' => $plugin, 'place' => 'a-place', 'created_at' => $now, 'updated_at' => $now]);
                DB::table('notification_preferences')->insert(['public_id' => $id, 'person_id' => $person, 'notification_key' => $key, 'channels' => '["email"]', 'created_at' => $now, 'updated_at' => $now]);
            }
            $client = 'clientOld0000000000001';
            DB::table('oauth_clients')->insert([
                'public_id' => $client, 'name' => 'Sample client', 'secret' => 'not-a-secret', 'grant_types' => '["authorization_code"]', 'revoked' => false, 'created_at' => $now, 'updated_at' => $now,
                'redirect_uris' => '["https://frontend.example.org/signIn/return","https://frontend.example.org/freshProof/return","https:\/\/frontend.example.org:8191\/freshProof\/return","https://app.example.org/deep/freshProof/return"]',
            ]);
            $session = DB::table('sign_in_sessions')->insertGetId(['public_id' => 'sessionOld000000000001', 'person_id' => $person, 'type' => 'browser', 'device' => 'A browser', 'made_from_address' => '192.0.2.1', 'created_at' => $now, 'updated_at' => $now]);
            $proof = DB::table('fresh_proofs')->insertGetId(['public_id' => 'proofOld00000000000001', 'sign_in_session_id' => $session, 'operation' => 'makePersonalToken', 'record_ids' => '[]', 'expires_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('fresh_proof_uses')->insert(['fresh_proof_id' => $proof, 'used_at' => $now]);
            foreach (['freshProof', 'securityProof', 'signIn'] as $index => $type) {
                DB::table('sign_in_links')->insert(['public_id' => 'linkOld00000000000000'.($index + 1), 'person_id' => $person, 'type' => $type, 'fingerprint' => 'fingerprint'.$index, 'expires_at' => $now, 'fresh_proof_id' => $index === 0 ? $proof : null, 'created_at' => $now, 'updated_at' => $now]);
            }
            DB::table('idempotency_keys')->insert(['caller' => 'someone', 'operation_id' => 'beginFreshProof', 'key' => 'k', 'request_fingerprint' => 'f', 'status' => 201, 'body' => '{"proofAddress":"x"}', 'created_at' => $now]);
            DB::table('cache')->insert(['key' => 'mh-cache-old-shape', 'value' => 'freshProof', 'expiration' => 0]);
        });
    }

    /**
     * The names of the catalog that hold the old words.
     *
     * @return list<string>
     */
    private function namesHoldingTheOldWords(): array
    {
        return array_values(array_map(static fn (\stdClass $row): string => (string) $row->name, DB::select(<<<'SQL'
            SELECT c.relname AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relname ILIKE '%proof%'
            UNION ALL SELECT conname FROM pg_constraint WHERE connamespace = 'public'::regnamespace AND conname ILIKE '%proof%'
            UNION ALL SELECT table_name || '.' || column_name FROM information_schema.columns WHERE table_schema = 'public' AND column_name ILIKE '%proof%'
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
