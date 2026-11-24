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
 * The migration that renames a page to a document (database/migrations/2026_11_18_469101_rename_pages_to_documents.php,
 * docs/design.md CNT-7, OPS-11), run on a database that holds pages: a scratch database is made from every
 * migration before it, on the code of today, and holds a page for members with two versions and a file, a
 * role that holds each of the three permission keys apart, an integration key that holds them beside
 * another key, and a kept answer of createPage and of another operation, each in the old shape. The
 * migration is run, and the trail holds one new entry, the rename's, as the system's doing, naming each old
 * name with its new one, and no entry written before differs; every row is read back under the new names
 * with its id and its values. Its body run once more writes no second entry. The chain still holds, and the
 * catalog names a page nowhere.
 *
 * The old-shaped rows are written with plain statements, inside the window the migrator opens, because no
 * code writes the old shape any more. A second case shows the migration refusing while a job waits.
 *
 * Its test that takes seconds is in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class RenamePagesToDocumentsMigrationTest extends TestCase
{
    use MigratesAnOlderSchema;

    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_18_469101_rename_pages_to_documents.php';

    #[Group('slow')]
    public function test_a_database_holding_pages_reads_back_under_the_new_names_with_one_entry_for_the_rename(): void
    {
        $scratch = TestRun::current()->name.'d';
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
            $this->assertTrue(DB::getSchemaBuilder()->hasTable('pages'), 'The scratch database holds the old names.');
            $ids = $this->writeOldRows();
            $entries = DB::select('SELECT * FROM audit_entries ORDER BY id');
            $last = (int) (end($entries)->id ?? 0);

            $this->migrate([database_path('migrations/'.self::MIGRATION)]);

            $new = DB::select('SELECT * FROM audit_entries WHERE id > ? ORDER BY id', [$last]);
            $this->assertCount(1, $new, 'The rename writes one entry.');
            $entry = $new[0];
            $this->assertSame(['change', 'updated', 'system', 'migration:pagesToDocuments', 'databaseMigration', '2026_11_18_469101_rename_pages_to_documents'], [$entry->type, $entry->action, $entry->actor_type, $entry->cause, $entry->record_type, $entry->record_public_id]);
            $named = [];
            foreach (json_decode((string) $entry->changes, true) as $change) {
                $named[$change['before']] = $change['after'];
            }
            $this->assertSame([
                'pages' => 'documents', 'page_versions' => 'document_versions', 'page_files' => 'document_files', 'page_version_files' => 'document_version_files',
                'page' => 'document', 'pageVersion' => 'documentVersion', 'pageFile' => 'documentFile', 'pageVersionFile' => 'documentVersionFile',
                'messages.page.read' => 'messages.document.mine.view', 'messages.page.viewAll' => 'messages.document.view', 'messages.page.manage' => 'messages.document.manage',
            ], ApiTestCase::withoutTags(array_slice($named, 0, 11, true)));
            $this->assertSame(['listPages' => 'listDocuments', 'createPage' => 'createDocument', 'removePageFile' => 'removeDocumentFile'], ApiTestCase::withoutTags(array_intersect_key($named, ['listPages' => true, 'createPage' => true, 'removePageFile' => true])));
            $this->assertCount(27, $named, 'Four tables, four types of record, three permissions and sixteen operations.');
            $this->assertEquals($entries, DB::select('SELECT * FROM audit_entries WHERE id <= ? ORDER BY id', [$last]), 'No entry written before differs.');

            $document = $this->row('documents', 'PageOldShape0000000001');
            $this->assertSame([$ids['page'], 'PageOldShape0000000001'], [$document->id, $document->public_id]);
            $versions = DB::table('document_versions')->where('document_id', $ids['page'])->orderBy('number')->get(['id', 'number', 'title', 'body', 'audience_set'])->map(static fn (\stdClass $row): array => (array) $row)->all();
            $this->assertSame([
                ['id' => $ids['first'], 'number' => 1, 'title' => 'Shop rules', 'body' => 'Wear glasses.', 'audience_set' => 'goodStanding'],
                ['id' => $ids['second'], 'number' => 2, 'title' => 'Shop rules', 'body' => 'Wear glasses and boots.', 'audience_set' => 'goodStanding'],
            ], ApiTestCase::withoutTags($versions));
            $file = $this->row('document_files', 'FileOldShape0000000001');
            $this->assertSame([$ids['file'], $ids['page'], 'plan.png', $ids['stored']], [$file->id, $file->document_id, $file->name, $file->stored_file_id]);
            $held = $this->row('document_version_files', 'HeldOldShape0000000001');
            $this->assertSame([$ids['second'], 'FileOldShape0000000001', 'plan.png', 'StoredOldShape00000001'], [$held->document_version_id, $held->document_file, $held->name, $held->stored_file]);
            $this->assertSame(['documentFile', $ids['page']], array_values((array) DB::table('stored_files')->where('id', $ids['stored'])->first(['purpose', 'owner_id'])));
            foreach (['documents' => 1, 'document_versions' => 2, 'document_files' => 1, 'document_version_files' => 1] as $table => $count) {
                $this->assertSame($count, DB::table($table)->count(), "{$table} holds what it held.");
            }

            $this->assertSame(['messages.document.create', 'messages.document.delete', 'messages.document.edit', 'messages.documentVersion.create', 'messages.document.mine.view', 'messages.document.view'], DB::table('role_permissions_apart')->where('role_id', $ids['role'])->orderBy('permission')->pluck('permission')->all());
            $this->assertSame(['messages.document.mine.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'messages.document.create', 'messages.document.delete', 'messages.document.edit', 'messages.documentVersion.create', 'messages.document.view'], json_decode((string) DB::table('integration_keys')->where('id', $ids['key'])->value('permissions'), true), 'The key holds the new keys, and its other permission as it was.');
            $this->assertSame(['readEvent'], DB::table('idempotency_keys')->whereIn('key', ['kept-create', 'kept-other'])->pluck('operation_id')->all(), 'The other operation\'s kept answer is still there.');

            DB::transaction(static function (): void {
                app(MigrationWindow::class)->during(static function (): void {
                    (require database_path('migrations/'.self::MIGRATION))->up();
                });
            });
            $this->assertSame(1, DB::table('audit_entries')->where('id', '>', $last)->count(), 'Run again, it writes no second entry.');

            $later = array_values(array_filter($files, static fn (string $file): bool => strcmp(basename($file), self::MIGRATION) > 0));
            if ($later !== []) {
                $this->migrate($later);
            }
            $this->assertSame([], $this->namesSayingPage(), 'The catalog names a page nowhere.');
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
            $this->assertTrue(DB::getSchemaBuilder()->hasTable('documents'));
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Write a page for members with two versions and a file, a role holding the three keys apart, an
     * integration key holding them beside another, and two kept answers, in the old shape.
     *
     * @return array<string, int> The row keys written, by what they are.
     */
    private function writeOldRows(): array
    {
        return $this->app->make(MigrationWindow::class)->during(static function (): array {
            $now = now()->toDateTimeString();
            $page = DB::table('pages')->insertGetId(['public_id' => 'PageOldShape0000000001', 'created_at' => $now, 'updated_at' => $now]);
            $first = DB::table('page_versions')->insertGetId(['public_id' => 'VersionOldShape0000001', 'page_id' => $page, 'number' => 1, 'title' => 'Shop rules', 'body' => 'Wear glasses.', 'audience_set' => 'goodStanding', 'created_at' => $now, 'updated_at' => $now]);
            $second = DB::table('page_versions')->insertGetId(['public_id' => 'VersionOldShape0000002', 'page_id' => $page, 'number' => 2, 'title' => 'Shop rules', 'body' => 'Wear glasses and boots.', 'audience_set' => 'goodStanding', 'created_at' => $now, 'updated_at' => $now]);
            $plugin = DB::table('plugins')->insertGetId(['public_id' => 'PluginOldShape00000001', 'name' => 'Disk'.bin2hex(random_bytes(4)), 'state' => 'inUse', 'manifest_version' => '1.0.0', 'manifest_hash' => str_repeat('a', 64), 'created_at' => $now, 'updated_at' => $now]);
            $stored = DB::table('stored_files')->insertGetId(['public_id' => 'StoredOldShape00000001', 'purpose' => 'pageFile', 'owner_id' => $page, 'file_type' => 'image/png', 'size_bytes' => 4, 'sha256' => str_repeat('e', 64), 'plugin_id' => $plugin, 'location' => 'one/place', 'kept_size_bytes' => 4, 'kept_sha256' => str_repeat('b', 64), 'created_at' => $now, 'updated_at' => $now]);
            $file = DB::table('page_files')->insertGetId(['public_id' => 'FileOldShape0000000001', 'page_id' => $page, 'name' => 'plan.png', 'stored_file_id' => $stored, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('page_version_files')->insert(['public_id' => 'HeldOldShape0000000001', 'page_version_id' => $second, 'page_file' => 'FileOldShape0000000001', 'name' => 'plan.png', 'file_type' => 'image/png', 'size_bytes' => 4, 'stored_file' => 'StoredOldShape00000001', 'created_at' => $now, 'updated_at' => $now]);
            $levels = ['members_level' => 'none', 'money_level' => 'none', 'events_level' => 'none', 'certifications_level' => 'none', 'access_level' => 'none', 'messages_level' => 'none', 'reports_level' => 'none', 'system_level' => 'none'];
            $role = DB::table('roles')->insertGetId(['public_id' => 'RoleOldShape0000000001', 'name' => 'Page keepers', ...$levels, 'created_at' => $now, 'updated_at' => $now]);
            foreach (['messages.page.read', 'messages.page.viewAll', 'messages.page.manage'] as $index => $permission) {
                DB::table('role_permissions_apart')->insert(['public_id' => 'ApartOldShape00000000'.$index, 'role_id' => $role, 'permission' => $permission, 'created_at' => $now, 'updated_at' => $now]);
            }
            $key = DB::table('integration_keys')->insertGetId([
                'public_id' => 'KeyOldShape00000000001', 'short_code' => 'oldshape', 'name' => 'Page reader', 'secret_hash' => str_repeat('c', 64), 'made_by_person' => 'PersonOldShape00000001',
                'permissions' => '["messages.page.read", "members.person.view", "messages.page.manage", "messages.page.viewAll"]', 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ([['kept-create', 'createPage'], ['kept-other', 'readEvent']] as [$keyText, $operation]) {
                DB::table('idempotency_keys')->insert(['caller' => 'person:PersonOldShape00000001', 'operation_id' => $operation, 'key' => $keyText, 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{}', 'created_at' => $now]);
            }

            return ['page' => $page, 'first' => $first, 'second' => $second, 'stored' => $stored, 'file' => $file, 'role' => $role, 'key' => $key];
        });
    }

    /**
     * One row, by its public id, which must be there.
     *
     * @param  string  $table  The table.
     * @param  string  $publicId  The row's public id.
     */
    private function row(string $table, string $publicId): \stdClass
    {
        $row = DB::table($table)->where('public_id', $publicId)->first();
        $this->assertInstanceOf(\stdClass::class, $row, "{$publicId} is in {$table}.");

        return $row;
    }

    /**
     * The names of the catalog that say page.
     *
     * @return list<string>
     */
    private function namesSayingPage(): array
    {
        return array_values(array_map(static fn (\stdClass $row): string => (string) $row->name, DB::select(<<<'SQL'
            SELECT c.relname AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relname ILIKE '%page%'
            UNION ALL SELECT conname FROM pg_constraint WHERE connamespace = 'public'::regnamespace AND conname ILIKE '%page%'
            UNION ALL SELECT table_name || '.' || column_name FROM information_schema.columns WHERE table_schema = 'public' AND column_name ILIKE '%page%'
            SQL)));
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
