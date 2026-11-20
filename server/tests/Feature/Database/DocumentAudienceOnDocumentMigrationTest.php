<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\Documents\Document;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\MigrationWindow;
use App\Services\Documents\DocumentBook;
use App\Services\Documents\DocumentInMenuColumn;
use App\Services\Documents\DocumentVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Database\MigratesAnOlderSchema;
use Tests\TestCase;
use Tests\TestRun;

/**
 * The migration that keeps a document's audience on the document (database/migrations/2026_11_19_484101_keep_a_documents_audience_on_the_document.php,
 * docs/design.md CNT-7), run on a database that holds documents: a scratch database is made from every
 * migration before it, on the code of today, and holds a document for everyone, one whose first version was
 * for members and whose second is for a role, and a retired one for a plan, each version in the old shape,
 * with a kept answer of createDocument and of another operation. The migration is run, and each document
 * holds its newest version's audience and is listed; the versions say what they said, without the audience;
 * the trail holds one new entry for each document, as the system's doing, and no entry written before differs;
 * each document is for the same people as before. The chain still holds.
 *
 * The old-shaped rows are written with plain statements, inside the window the migrator opens, because no code
 * writes the old shape any more.
 *
 * Its test takes seconds, so it is in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class DocumentAudienceOnDocumentMigrationTest extends TestCase
{
    use MigratesAnOlderSchema;

    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_19_484101_keep_a_documents_audience_on_the_document.php';

    /** The role the second document is for now. */
    private const string ROLE = 'RoleOldShape0000000001';

    /** The plan the retired document is for. */
    private const string PLAN = 'PlanOldShape0000000001';

    #[Group('slow')]
    public function test_each_document_takes_its_newest_versions_audience_and_is_listed_with_one_entry_each_and_the_same_readers(): void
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
            $ids = $this->writeOldRows();
            $before = $this->audiences($ids);
            $this->assertSame([null, 'roleHolders/'.self::ROLE, 'onPlan/'.self::PLAN], array_values($before), 'Read as the code reads a database not yet upgraded.');
            $versions = DB::table('document_versions')->orderBy('id')->get(['id', 'public_id', 'document_id', 'number', 'title', 'body', 'made_by_person_id', 'created_at', 'updated_at'])->all();
            $entries = DB::select('SELECT * FROM audit_entries ORDER BY id');
            $last = (int) (end($entries)->id ?? 0);

            $this->migrate([database_path('migrations/'.self::MIGRATION)]);

            $documents = DB::table('documents')->orderBy('id')->get(['id', 'audience_set', 'audience_record', 'in_menu', 'retired_at'])->all();
            $this->assertSame([
                [$ids['open'], null, null, true],
                [$ids['changed'], 'roleHolders', self::ROLE, true],
                [$ids['retired'], 'onPlan', self::PLAN, true],
            ], array_map(static fn (\stdClass $row): array => [$row->id, $row->audience_set, $row->audience_record, $row->in_menu], $documents));
            $this->assertNotNull($documents[2]->retired_at, 'The retired document is still retired.');
            $this->assertEquals($versions, DB::table('document_versions')->orderBy('id')->get(['id', 'public_id', 'document_id', 'number', 'title', 'body', 'made_by_person_id', 'created_at', 'updated_at'])->all(), 'Every version says what it said.');
            $this->assertFalse(DB::getSchemaBuilder()->hasColumn('document_versions', 'audience_set'));
            $this->assertFalse(DB::getSchemaBuilder()->hasColumn('document_versions', 'audience_record'));

            $new = DB::select('SELECT * FROM audit_entries WHERE id > ? ORDER BY id', [$last]);
            $this->assertCount(3, $new, 'One entry for each document.');
            foreach ($new as $index => $entry) {
                $this->assertSame(['document', 'updated', 'system', 'migration:documentAudienceOnDocument'], [$entry->record_type, $entry->action, $entry->actor_type, $entry->cause]);
                $this->assertSame([$ids['open'], $ids['changed'], $ids['retired']][$index], (int) DB::table('documents')->where('public_id', $entry->record_public_id)->value('id'));
            }
            $this->assertEquals($entries, DB::select('SELECT * FROM audit_entries WHERE id <= ? ORDER BY id', [$last]), 'No entry written before differs.');
            $this->assertSame(['readEvent'], DB::table('idempotency_keys')->whereIn('key', ['kept-create', 'kept-other'])->pluck('operation_id')->all(), 'The other operation\'s kept answer is still there.');
            $this->assertSame($before, $this->audiences($ids), 'Each document is for the same people as before.');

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
            $this->app->instance(DocumentInMenuColumn::class, new DocumentInMenuColumn($this->app->make(ConnectionResolverInterface::class)));
            $this->app->make(DocumentInMenuColumn::class)->isThere();
            $server->exec('DROP DATABASE IF EXISTS "'.$scratch.'" WITH (FORCE)');
        }
    }

    /**
     * Who each document is for, as the code reads it from the database as it is now: a set and the record it
     * names, or null for everyone.
     *
     * @param  array<string, int>  $ids  The documents' row keys, by what they are.
     * @return array<string, ?string> By what they are.
     */
    private function audiences(array $ids): array
    {
        $this->app->instance(DocumentInMenuColumn::class, new DocumentInMenuColumn($this->app->make(ConnectionResolverInterface::class)));
        $versions = $this->app->make(DocumentVersions::class);
        $read = [];
        foreach ($ids as $what => $key) {
            $document = $this->app->make(DocumentBook::class)->find((string) DB::table('documents')->where('id', $key)->value('public_id'));
            $this->assertInstanceOf(Document::class, $document);
            $audience = $versions->audienceOf($document, $versions->current($document));
            $read[$what] = $audience === null ? null : $audience->key->value.'/'.$audience->recordId;
        }

        return $read;
    }

    /**
     * Write a document for everyone, one whose first version was for members and whose second is for a role,
     * a retired one for a plan, and two kept answers, in the old shape.
     *
     * @return array<string, int> The documents' row keys, by what they are.
     */
    private function writeOldRows(): array
    {
        return $this->app->make(MigrationWindow::class)->during(static function (): array {
            $now = now()->toDateTimeString();
            $document = static fn (string $publicId, ?string $retiredAt): int => DB::table('documents')->insertGetId(['public_id' => $publicId, 'retired_at' => $retiredAt, 'created_at' => $now, 'updated_at' => $now]);
            $version = static function (string $publicId, int $documentKey, int $number, ?string $set, ?string $record) use ($now): void {
                DB::table('document_versions')->insert(['public_id' => $publicId, 'document_id' => $documentKey, 'number' => $number, 'title' => 'Title '.$number, 'body' => "Words {$number}.\n", 'audience_set' => $set, 'audience_record' => $record, 'created_at' => $now, 'updated_at' => $now]);
            };
            $open = $document('DocumentOldShape000001', null);
            $version('VersionOldShape0000001', $open, 1, null, null);
            $changed = $document('DocumentOldShape000002', null);
            $version('VersionOldShape0000002', $changed, 1, 'goodStanding', null);
            $version('VersionOldShape0000003', $changed, 2, 'roleHolders', self::ROLE);
            $retired = $document('DocumentOldShape000003', $now);
            $version('VersionOldShape0000004', $retired, 1, 'onPlan', self::PLAN);
            foreach ([['kept-create', 'createDocument'], ['kept-other', 'readEvent']] as [$keyText, $operation]) {
                DB::table('idempotency_keys')->insert(['caller' => 'person:PersonOldShape00000001', 'operation_id' => $operation, 'key' => $keyText, 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{}', 'created_at' => $now]);
            }

            return ['open' => $open, 'changed' => $changed, 'retired' => $retired];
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
