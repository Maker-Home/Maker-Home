<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Enums\Catalogue\Permission;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\MigrationWindow;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;
use Tests\Feature\Items\RecurringItemsTestCase;
use Tests\Support\Database\MigratesAnOlderSchema;
use Tests\TestRun;

/**
 * The migration that rewrites the items' old permission keys an integration key holds
 * (database/migrations/2026_11_18_478101_rename_the_items_permissions_held_by_integration_keys.php). On a
 * scratch database made from every migration before it, a key holds two old names beside another
 * permission, a second holds a made-up name that begins as an old one, and a third holds none. The
 * migration is run: the first holds the new names in their places and its other permission as it was,
 * the other two are as they were, and the trail holds one new entry, the rename's, as the system's doing,
 * naming each old key with its new one. Its body run once more changes nothing and writes no second
 * entry, and the chain still holds. A second case gives a key made through the API the old name of
 * reading a recurring item, runs the migration's body, and reads the item with the key.
 *
 * The old-shaped keys are written with plain statements, inside the window the migrator opens, because
 * no code writes an old name any more.
 *
 * Its test that takes seconds is in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class RenameItemsPermissionsOfKeysMigrationTest extends RecurringItemsTestCase
{
    use MigratesAnOlderSchema;

    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_18_478101_rename_the_items_permissions_held_by_integration_keys.php';

    #[Group('slow')]
    public function test_a_key_holding_an_old_name_holds_the_new_one_with_one_entry_for_the_rename(): void
    {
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
            $ids = $this->writeOldKeys();
            $untouched = DB::table('integration_keys')->whereIn('id', [$ids['longer'], $ids['none']])->orderBy('id')->get()->all();
            $entries = DB::select('SELECT * FROM audit_entries ORDER BY id');
            $last = (int) (end($entries)->id ?? 0);

            $this->migrate([database_path('migrations/'.self::MIGRATION)]);

            $this->assertSame(['members.recurringItem.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'members.item.create', 'members.item.edit'], $this->permissionsOf($ids['old']), 'The key holds the new names, and its other permission as it was.');
            $this->assertEquals($untouched, DB::table('integration_keys')->whereIn('id', [$ids['longer'], $ids['none']])->orderBy('id')->get()->all(), 'A longer name and a key holding no old name are not written.');

            $new = DB::select('SELECT * FROM audit_entries WHERE id > ? ORDER BY id', [$last]);
            $this->assertCount(1, $new, 'The rename writes one entry.');
            $entry = $new[0];
            $this->assertSame(['change', 'updated', 'system', 'migration:itemsPermissionsOfKeys', 'databaseMigration', '2026_11_18_478101_rename_the_items_permissions_held_by_integration_keys'], [$entry->type, $entry->action, $entry->actor_type, $entry->cause, $entry->record_type, $entry->record_public_id]);
            $named = [];
            foreach (json_decode((string) $entry->changes, true) as $change) {
                $named[$change['before']] = $change['after'];
            }
            $this->assertCount(10, $named, 'The ten keys of the items.');
            $this->assertSame(['members.serviceHolding.view' => 'members.recurringItem.view', 'members.recurringItem.mine.view', 'money.service.manage' => 'money.item.manage'], ApiTestCase::withoutTags(array_intersect_key($named, ['members.serviceHolding.view' => true, 'money.service.manage' => true])));
            $this->assertEquals($entries, DB::select('SELECT * FROM audit_entries WHERE id <= ? ORDER BY id', [$last]), 'No entry written before differs.');

            $keys = DB::table('integration_keys')->orderBy('id')->get()->all();
            $this->runMigrationBody();
            $this->assertEquals($keys, DB::table('integration_keys')->orderBy('id')->get()->all(), 'Run again, it changes no key.');
            $this->assertSame(1, DB::table('audit_entries')->where('id', '>', $last)->count(), 'Run again, it writes no second entry.');

            $verdict = $this->app->make(AuditChainVerifier::class)->verify();
            $this->assertNull($verdict->brokenAt, (string) $verdict->reason);
        } finally {
            DB::disconnect($connectionName);
            config([$setting => $original]);
            DB::purge($connectionName);
            $server->exec('DROP DATABASE IF EXISTS "'.$scratch.'" WITH (FORCE)');
        }
    }

    public function test_a_key_that_held_the_old_name_of_viewing_a_recurring_item_reads_one_afterwards(): void
    {
        $member = $this->member();
        $holding = $this->holdings->given($member, $this->yearly($this->items->item(numbered: false)), $this->people->person());
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::ReportsReportRunExportPersonalData]);
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Key '.$this->ids->next()->value, 'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'), 'permissions' => [Permission::MembersRecurringItemView->value, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView->value, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView->value, Permission::ReportsReportRunExportPersonalData->value]], $admin)
            ->assertStatus(201);
        $headers = ['MH-Integration-Key' => (string) $made->json('key')];
        $this->app->make(MigrationWindow::class)->during(static function () use ($made): void {
            DB::table('integration_keys')->where('public_id', (string) $made->json('integrationKey.id'))->update(['permissions' => '["members.serviceHolding.view", "members.person.view", "members.membership.view", "reports.reportRun.exportPersonalData"]']);
        });
        $this->callOperation('GET', '/api/v1/recurringItems/'.$holding->public_id, headers: $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->runMigrationBody();

        $this->callOperation('GET', '/api/v1/recurringItems/'.$holding->public_id, headers: $headers)->assertStatus(200)->assertJsonPath('id', $holding->public_id);
    }

    /**
     * Write a key holding two old names beside another permission, one holding a made-up name that begins
     * as an old one, and one holding none, in the old shape.
     *
     * @return array<string, int> The keys' row ids, by what they hold.
     */
    private function writeOldKeys(): array
    {
        return $this->app->make(MigrationWindow::class)->during(static function (): array {
            $now = now()->toDateTimeString();
            $ids = [];
            foreach ([
                'old' => '["members.serviceHolding.view", "members.person.view", "money.service.manage"]',
                'longer' => '["members.serviceHolding.viewed", "members.person.view"]',
                'none' => '["members.person.view"]',
            ] as $what => $permissions) {
                $ids[$what] = DB::table('integration_keys')->insertGetId([
                    'public_id' => 'KeyOldItems'.str_pad($what, 11, '0'), 'short_code' => 'old'.$what, 'name' => 'Key '.$what, 'secret_hash' => str_repeat('c', 64),
                    'made_by_person' => 'PersonOldShape00000001', 'permissions' => $permissions, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            return $ids;
        });
    }

    /**
     * The permissions a key holds, in their order.
     *
     * @param  int  $id  The key's row id.
     * @return list<string>
     */
    private function permissionsOf(int $id): array
    {
        return json_decode((string) DB::table('integration_keys')->where('id', $id)->value('permissions'), true);
    }

    /**
     * Run the migration's body once more, inside the window the migrator opens.
     */
    private function runMigrationBody(): void
    {
        DB::transaction(static function (): void {
            app(MigrationWindow::class)->during(static function (): void {
                (require database_path('migrations/'.self::MIGRATION))->up();
            });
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
