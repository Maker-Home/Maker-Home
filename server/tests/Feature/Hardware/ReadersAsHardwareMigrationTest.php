<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyKind;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\MigrationWindow;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\IntegrationKeys\KeyText;
use App\Support\PublicIdGenerator;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\TestRun;

/**
 * The database change that makes a reader of each key given the access check
 * (database/migrations/2026_11_15_640101_add_hardware.php), run on a database that holds such keys, in the
 * order an upgrade applies it: a scratch database is made from every migration before it, keys of the
 * old shape are written, the change is run, then every migration after it. A working key given the check
 * becomes a reader named as the key, added by the key's maker, with the words it showed and the
 * demonstration it was in, held to the reader's shape and still working with the same text; a revoked
 * key given the check and a key not given it are left as they were; the key's own columns of the screen
 * and the demonstration are gone; and the audit trail's chain still holds.
 *
 * The old-shaped rows are written with plain statements, inside the window the migrator opens, because
 * no code writes the old shape any more.
 */
final class ReadersAsHardwareMigrationTest extends TestCase
{
    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_15_640101_add_hardware.php';

    public function test_each_working_key_given_the_check_becomes_a_reader_with_what_it_showed_and_its_demonstration(): void
    {
        $scratch = TestRun::current()->name.'h';
        $server = $this->lockedServerConnection($scratch);
        $connectionName = DB::getDefaultConnection();
        $setting = "database.connections.{$connectionName}.database";
        $original = config($setting);
        try {
            $server->exec('CREATE DATABASE "'.$scratch.'"');
            config([$setting => $scratch]);
            DB::purge($connectionName);
            $files = glob(database_path('migrations/*.php')) ?: [];
            sort($files);
            $this->migrate(array_values(array_filter($files, static fn (string $file): bool => strcmp(basename($file), self::MIGRATION) < 0)));
            $this->assertFalse(DB::getSchemaBuilder()->hasTable('hardware'), 'Nothing of the change has run.');
            $old = $this->writeOldKeys();
            $this->migrate([database_path('migrations/'.self::MIGRATION)]);
            $later = array_values(array_filter($files, static fn (string $file): bool => strcmp(basename($file), self::MIGRATION) > 0));
            if ($later !== []) {
                $this->migrate($later);
            }

            $this->assertReadBack($old);
            $verdict = $this->app->make(AuditChainVerifier::class)->verify();
            $this->assertNull($verdict->brokenAt, (string) $verdict->reason);
        } finally {
            DB::disconnect($connectionName);
            config([$setting => $original]);
            DB::purge($connectionName);
            $server->exec('DROP DATABASE IF EXISTS "'.$scratch.'" WITH (FORCE)');
        }
    }

    /**
     * Write a person and three keys in the old shape: a working one given the check, with words and a
     * demonstration, made by the person; a revoked one given the check; and one not given it.
     *
     * @return array{person: int, reader: string, readerText: string, revoked: string, general: string, demonstrationEndsAt: string}
     */
    private function writeOldKeys(): array
    {
        $ids = $this->app->make(PublicIdGenerator::class);
        $now = now()->utc();
        $text = new KeyText('benchOldShap', str_repeat('a', 31).'b');
        $person = 0;
        $personId = $ids->next()->value;
        $reader = $ids->next()->value;
        $revoked = $ids->next()->value;
        $general = $ids->next()->value;
        $endsAt = $now->addHour()->format('Y-m-d H:i:s.uP');
        $this->app->make(MigrationWindow::class)->during(function () use (&$person, $personId, $reader, $revoked, $general, $text, $now, $endsAt): void {
            $person = DB::table('people')->insertGetId(['public_id' => $personId, 'name' => 'Old Shape', 'created_at' => $now, 'updated_at' => $now]);
            $row = static fn (string $id, string $shortCode, string $name, array $permissions): array => [
                'public_id' => $id, 'short_code' => $shortCode, 'name' => $name, 'permissions' => json_encode($permissions, JSON_THROW_ON_ERROR),
                'secret_hash' => KeyText::hashOf(str_repeat('c', 32)), 'made_by_person' => $personId, 'created_at' => $now, 'updated_at' => $now,
            ];
            DB::table('integration_keys')->insert([
                ...$row($reader, $text->shortId, 'Old laser', ['access.check.start', 'system.job.view']),
                'secret_hash' => $text->secretHash(),
                'screen_layout' => 'welcome',
                'screen_values' => json_encode([['heading', 'Welcome'], ['note', 'Scan here']], JSON_THROW_ON_ERROR),
                'demonstration_name' => 'frontDoor',
                'demonstration_ends_at' => $endsAt,
            ]);
            DB::table('integration_keys')->insert([...$row($revoked, 'oldRevoked01', 'Old door', ['access.check.start']), 'revoked_at' => $now]);
            DB::table('integration_keys')->insert($row($general, 'oldGeneral01', 'Old script', ['system.job.view']));
        });

        return ['person' => $person, 'reader' => $reader, 'readerText' => $text->text(), 'revoked' => $revoked, 'general' => $general, 'demonstrationEndsAt' => $endsAt];
    }

    /**
     * Read the keys back under the shape the code has now.
     *
     * @param  array{person: int, reader: string, readerText: string, revoked: string, general: string, demonstrationEndsAt: string}  $old  What was written.
     */
    private function assertReadBack(array $old): void
    {
        $keys = $this->app->make(IntegrationKeyService::class);
        $this->app->forgetInstance(HardwareService::class);
        $key = $keys->liveKeyOf($old['readerText']);
        $this->assertInstanceOf(IntegrationKey::class, $key, 'The reader\'s key keeps its text and works.');
        $this->assertSame($old['reader'], $key->public_id);
        $this->assertSame(IntegrationKeyKind::Hardware, $key->kind());
        $this->assertSame(['access.check.start'], $key->permissions, 'It is held to the reader\'s shape.');
        $this->assertSame([Permission::AccessCheckStart], $keys->heldBy($key->publicId()));
        $hardware = $this->app->make(HardwareService::class)->ofKey($key);
        $this->assertInstanceOf(Hardware::class, $hardware);
        $this->assertSame(['Old laser', 'reader', $old['person'], null, null], [$hardware->name, $hardware->kind, $hardware->added_by_person_id, $hardware->set_up_fingerprint, $hardware->retired_at]);
        $this->assertSame(['layout' => 'welcome', 'values' => ['heading' => 'Welcome', 'note' => 'Scan here']], ['layout' => $hardware->screen()->layout, 'values' => $hardware->screen()->values]);
        $demonstration = $hardware->demonstrationAt(now());
        $this->assertNotNull($demonstration);
        $this->assertSame('frontDoor', $demonstration->name);
        $this->assertSame(strtotime($old['demonstrationEndsAt']), $demonstration->endsAt->getTimestamp());
        $this->assertSame(1, $this->stored(Hardware::class)->count(), 'One reader is made, of the one working key given the check.');
        foreach ([$old['revoked'], $old['general']] as $id) {
            $this->assertNull(DB::table('integration_keys')->where('public_id', $id)->value('hardware_id'));
        }
        $this->assertSame(['system.job.view'], json_decode((string) DB::table('integration_keys')->where('public_id', $old['general'])->value('permissions'), true));
        foreach (['screen_layout', 'screen_values', 'demonstration_name', 'demonstration_ends_at'] as $column) {
            $this->assertFalse(DB::getSchemaBuilder()->hasColumn('integration_keys', $column), "{$column} is gone from the keys.");
        }
        $this->assertSame(1, DB::table('audit_entries')->where('record_kind', 'hardware')->where('record_public_id', $hardware->public_id)->where('action', 'created')->count());
    }

    /**
     * Run some migrations, as an upgrade does.
     *
     * @param  list<string>  $files  The migrations' files.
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

    /**
     * A query over one of the part's records, for reading back what a service stored.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model  The record's model.
     * @return Builder<TModel>
     */
    private function stored(string $model): Builder
    {
        return (new $model)->newQuery();
    }
}
