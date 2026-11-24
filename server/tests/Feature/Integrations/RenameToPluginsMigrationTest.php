<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\Hooks\OutboundHttp;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Hooks\WebhookDeliveryState;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\Queues\QueueRecordType;
use App\Http\Resources\Hooks\HookDelivery;
use App\Http\Resources\Hooks\WebhookDelivery;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\MigrationWindow;
use App\Services\Hooks\WebhookDeliveries;
use App\Services\Hooks\WebhookSender;
use App\Services\Integrations\PluginFaults;
use App\Services\Integrations\PluginSettingValues;
use App\Services\Integrations\PluginStores;
use App\Services\Integrations\UnfitPluginReports;
use App\Services\Settings\StoredSettings;
use App\Support\Backups\BackupSettings;
use App\Support\Files\FilesSettings;
use App\Support\Integrations\IntegrationSettings;
use App\Support\PublicIdGenerator;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\UnreadableSecret;
use App\Support\System\AlertHandler;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\Database\MigratesAnOlderSchema;
use Tests\Support\Hooks\FakeOutboundHttp;
use Tests\TestCase;
use Tests\TestRun;

/**
 * The migration that renames what the code called a provider to a plugin
 * (database/migrations/2026_11_14_400000_rename_providers_to_plugins.php), run on a database that holds
 * the old names, in the order an upgrade applies them: a scratch database is made from every migration
 * before it, a row of every type the migration rewrites is written in the old shape, the migration is
 * run, then every migration after it, and each row is read back under the names the code has now. A
 * webhook delivery's body, which the migration leaves as the old code wrote it, no longer reads: the log
 * reads the delivery without it, and it is never posted but failed for good. The secrets decrypt under their new key purposes and no longer under the
 * old, the audit trail's chain still holds, the catalog names the old word nowhere but the sign-on
 * library's column, and every table it touches is as a fresh install builds it, which is the run's own
 * database.
 *
 * The old-shaped rows are written with plain statements, inside the window the migrator opens, because
 * no code writes the old shape any more. A second case shows the migration refusing while a job queued
 * under the old names waits, changing nothing.
 */
final class RenameToPluginsMigrationTest extends TestCase
{
    use MigratesAnOlderSchema;

    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_14_400000_rename_providers_to_plugins.php';

    /** @var list<string> The tables, by their new names, the migration renames or renames a column of. */
    private const array TOUCHED = [
        'plugins', 'plugin_settings', 'plugin_store_entries', 'plugin_faults', 'charges', 'chat_accounts', 'import_links', 'import_runs',
        'incoming_webhooks', 'messages', 'notification_shared_places', 'payment_methods', 'payments', 'queue_shared_places', 'stored_files',
        'untied_chat_accounts', 'oauth_clients',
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

            // In the order an upgrade applies them: every migration before the rename, the old rows, the rename, then every one after it.
            $files = $this->migrationFiles();
            $this->migrateAnOlderSchema(array_values(array_filter($files, static fn (string $file): bool => strcmp(basename($file), self::MIGRATION) < 0)));
            $this->assertTrue(DB::getSchemaBuilder()->hasTable('providers'), 'The scratch database holds the old names.');
            $this->assertFalse(DB::getSchemaBuilder()->hasTable('plugins'), 'Nothing after the rename has run.');
            $old = $this->writeOldRows();
            $this->migrate([database_path('migrations/'.self::MIGRATION)]);
            $later = array_values(array_filter($files, static fn (string $file): bool => strcmp(basename($file), self::MIGRATION) > 0));
            if ($later !== []) {
                $this->migrate($later);
            }

            $this->assertReadBack($old);
            $this->assertSame([], $this->namesHoldingTheOldWord(), 'The catalog names the old word nowhere but the sign-on library\'s column.');
            $verdict = $this->app->make(AuditChainVerifier::class)->verify();
            $this->assertNull($verdict->brokenAt, (string) $verdict->reason);
            $upgraded = $this->catalog();
            $this->assertSame([], array_values(array_diff(array_keys($upgraded), array_keys($fresh))), 'Every table of the upgraded database is in a fresh install.');
            // The tables the migration renames or whose columns it renames are compared whole. The rest are left
            // out: the run's database may hold tables other tests made, and indexes that deferred steps another
            // test ran have built, which a migration alone does not.
            $touched = array_flip(self::TOUCHED);
            $this->assertEquals(array_intersect_key($fresh, $touched), array_intersect_key($upgraded, $touched), 'The upgraded schema is the one a fresh install builds.');
        } finally {
            DB::disconnect($connectionName);
            config([$setting => $original]);
            DB::purge($connectionName);
            $server->exec('DROP DATABASE IF EXISTS "'.$scratch.'" WITH (FORCE)');
        }
    }

    public function test_it_refuses_while_a_job_queued_under_the_old_names_waits_and_changes_nothing(): void
    {
        $window = $this->app->make(MigrationWindow::class);
        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{"displayName":"Providers\\\\Slack\\\\Work"}', 'attempts' => 0, 'available_at' => 0, 'created_at' => 0]);
            });
            try {
                $window->during(static function (): void {
                    (require database_path('migrations/'.self::MIGRATION))->up();
                });
                $this->fail('The migration ran with a job under the old names waiting.');
            } catch (\RuntimeException $refused) {
                $this->assertStringContainsString('holds 1 job(s) under the old names', $refused->getMessage());
            }
            $this->assertTrue(DB::getSchemaBuilder()->hasTable('plugins'));
            $this->assertFalse(DB::getSchemaBuilder()->hasTable('providers'));
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Write one row of every type the migration rewrites, in the shape the old code wrote it.
     *
     * @return array<string, string> What the reads back look for: the plugin's public id, the two secrets
     *                               and the public id of the permission held apart.
     */
    private function writeOldRows(): array
    {
        $ids = $this->app->make(PublicIdGenerator::class);
        $keyring = $this->app->make(Keyring::class);
        $now = now();
        $id = static fn (): string => $ids->next()->value;
        $plugin = $id();
        $settingSecret = json_encode('setting-'.$id(), JSON_THROW_ON_ERROR);
        $storeSecret = 'store-'.$id();

        $apart = '';
        $delivery = $id();
        // A delivery's body as the old code wrote it, which the migration leaves as it was.
        $oldBody = static fn (string $hookId): string => json_encode([
            'id' => $hookId, 'name' => 'provider.changed', 'version' => 1, 'happenedAt' => $now->copy()->utc()->format('Y-m-d\\TH:i:s.up'),
            'ids' => ['providerId' => $plugin], 'changedFields' => [], 'facts' => null,
        ], JSON_THROW_ON_ERROR);
        $this->app->make(MigrationWindow::class)->during(function () use ($id, $keyring, $now, $plugin, $settingSecret, $storeSecret, $delivery, $oldBody, &$apart): void {
            $person = DB::table('people')->insertGetId(['public_id' => $id(), 'name' => 'Old Shape', 'created_at' => $now, 'updated_at' => $now]);
            $record = DB::table('providers')->insertGetId(['public_id' => $plugin, 'name' => 'OldShape', 'state' => 'inUse', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('provider_settings')->insert(['public_id' => $id(), 'provider_id' => $record, 'key' => 'token', 'encrypted_value' => $keyring->encrypt(new KeyPurpose('providerSettings', 1), $settingSecret), 'created_at' => $now, 'updated_at' => $now]);
            DB::table('provider_store_entries')->insert(['public_id' => $id(), 'provider_id' => $record, 'key' => 'renewal', 'encrypted_value' => $keyring->encrypt(new KeyPurpose('providerStoreSecrets', 1), $storeSecret), 'created_at' => $now, 'updated_at' => $now]);
            $fault = $id();
            DB::table('provider_faults')->insert(['public_id' => $fault, 'provider_id' => $record, 'kind' => 'threw', 'summary' => 'messageTransport.send: It threw.', 'occurred_at' => $now]);

            // A starting role made by the migrations before this one holds the catalogue's new keys; one that holds this key apart already is not chosen.
            $role = (int) DB::table('roles')->whereNotIn('id', DB::table('role_permissions_apart')->where('permission', Permission::SystemPluginManage->value)->select('role_id'))->orderBy('id')->value('id');
            $apart = $id();
            DB::table('role_permissions_apart')->insert(['public_id' => $apart, 'role_id' => $role, 'permission' => 'system.provider.manage', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('integration_keys')->insert(['public_id' => $id(), 'short_code' => 'oldshape', 'name' => 'Old shape', 'permissions' => json_encode(['people.read', 'system.provider.view'], JSON_THROW_ON_ERROR), 'secret_hash' => 'x', 'made_by_person' => 'system', 'created_at' => $now, 'updated_at' => $now]);
            foreach (['providerCallSeconds' => '17', 'providerFaultKeepDays' => '23', 'filesStorageProvider' => '"OldShape"', 'backupDestinationProvider' => '"OldShape"'] as $name => $value) {
                DB::table('settings')->insert(['public_id' => $id(), 'name' => $name, 'value' => $value, 'created_at' => $now, 'updated_at' => $now]);
            }

            $hookId = $id();
            $outbox = DB::table('hook_outbox')->insertGetId(['public_id' => $hookId, 'name' => 'provider.changed', 'version' => 1, 'happened_at' => $now, 'ids' => json_encode(['providerId' => $plugin], JSON_THROW_ON_ERROR), 'changed_fields' => '[]', 'facts' => json_encode(['capability' => 'messageTransport', 'state' => 'off'], JSON_THROW_ON_ERROR), 'created_at' => $now]);
            $subscription = DB::table('webhook_subscriptions')->insertGetId(['public_id' => $id(), 'address' => 'https://hooks.example.test/old', 'hooks' => json_encode(['provider.changed', 'person.merged'], JSON_THROW_ON_ERROR), 'carries_personal_data' => false, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('hook_deliveries')->insert(['public_id' => $delivery, 'webhook_subscription_id' => $subscription, 'hook_outbox_id' => $outbox, 'hook_name' => 'provider.changed', 'body' => $oldBody($hookId), 'state' => 'waiting', 'attempts' => 0, 'created_at' => $now, 'updated_at' => $now]);

            DB::table('messages')->insert(['public_id' => $id(), 'person_id' => $person, 'notification_key' => 'board.providerSettingsChanged', 'channel' => 'email', 'address' => 'old.shape@example.test', 'provider_id' => $record, 'provider_message_ref' => 'outside-ref-1', 'state' => 'sent', 'state_changed_at' => $now, 'parameters' => '{}', 'dedupe_key' => $id(), 'test' => false, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('notification_wordings')->insert(['public_id' => $id(), 'notification_key' => 'board.providerSettingsChanged', 'version' => 'short', 'body' => 'Changed.', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('notification_shared_places')->insert(['public_id' => $id(), 'notification_key' => 'board.providerSettingsChanged', 'provider_id' => $record, 'place' => 'C0LDSHAPE', 'created_at' => $now, 'updated_at' => $now]);

            DB::table('queue_item_notes')->insert(['public_id' => $id(), 'queue_key' => 'systemFaults', 'record_kind' => 'providerFault', 'record_reference' => $fault, 'person_id' => $person, 'text' => 'Seen.', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('queue_item_takes')->insert(['public_id' => $id(), 'queue_key' => 'systemFaults', 'record_kind' => 'providerFault', 'record_reference' => $fault, 'person_id' => $person, 'taken_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('queue_items_counted')->insert(['queue_key' => 'systemFaults', 'transport_id' => $plugin, 'place' => 'C0LDSHAPE', 'item_origin' => "queueItem.systemFaults.providerFault.{$fault}.1", 'line_origin' => "queueItemsMore.queueItem.systemFaults.providerFault.{$fault}.1", 'created_at' => $now]);

            DB::table('payments')->insert(['public_id' => $id(), 'payer_person_id' => $person, 'method' => 'provider', 'provider' => $plugin, 'reference' => 'old-shape-payment', 'amount' => 500, 'currency' => 'USD', 'received_on' => $now->toDateString(), 'brought_by_import' => false, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('charges')->insert(['public_id' => $id(), 'person_id' => $person, 'provider_id' => $record, 'origin' => 'renewal', 'state' => 'failed', 'amount' => 500, 'currency' => 'USD', 'description' => 'Old shape', 'payer_present' => false, 'ordered_at' => $now, 'provider_reference' => 'company-charge-1', 'failure_reason' => 'providerFault', 'created_at' => $now, 'updated_at' => $now]);

            DB::table('scheduled_jobs')->insert(['public_id' => $id(), 'job' => 'imports.mirror', 'schedule' => 'daily', 'parameters' => json_encode(['providerId' => $plugin], JSON_THROW_ON_ERROR), 'created_at' => $now, 'updated_at' => $now]);
            DB::table('log_entries')->insert(['public_id' => $id(), 'at' => $now, 'level' => 'error', 'message' => 'Old shape.', 'context' => json_encode(['loggedByProvider' => 'OldShape', 'providerFaultId' => $fault, 'systemFaultShownAs' => 'unfitProvider', 'unfitProvider' => 'OldShape'], JSON_THROW_ON_ERROR)]);
            DB::table('idempotency_keys')->insert(['caller' => 'old', 'operation_id' => 'changeProviderState', 'key' => $id(), 'request_fingerprint' => 'x', 'status' => 200, 'body' => '{"providerId":"x"}', 'created_at' => $now]);
        });

        return ['plugin' => $plugin, 'settingSecret' => $settingSecret, 'storeSecret' => $storeSecret, 'apart' => $apart, 'delivery' => $delivery];
    }

    /**
     * Read every row back under the names the code has now.
     *
     * @param  array<string, string>  $old  What {@see writeOldRows()} wrote.
     */
    private function assertReadBack(array $old): void
    {
        $keyring = $this->app->make(Keyring::class);
        $record = DB::table('plugins')->where('public_id', $old['plugin'])->sole();
        $this->assertSame('OldShape', $record->name);

        $setting = DB::table('plugin_settings')->where('plugin_id', $record->id)->first();
        $this->assertSame($old['settingSecret'], $keyring->decrypt(PluginSettingValues::purpose(), (string) $setting?->encrypted_value));
        $entry = DB::table('plugin_store_entries')->where('plugin_id', $record->id)->first();
        $this->assertSame($old['storeSecret'], $keyring->decrypt(PluginStores::purpose(), (string) $entry?->encrypted_value));
        try {
            $keyring->decrypt(new KeyPurpose('providerSettings', 1), (string) $setting?->encrypted_value);
            $this->fail('The secret still reads under its old purpose.');
        } catch (UnreadableSecret) {
            // Encrypted again under the new purpose alone.
        }
        $this->assertSame(1, DB::table('plugin_faults')->where('plugin_id', $record->id)->count());

        $this->assertSame(Permission::SystemPluginManage->value, DB::table('role_permissions_apart')->where('public_id', $old['apart'])->value('permission'));
        $this->assertSame(['people.read', Permission::SystemPluginFaultView, Permission::SystemPluginSettingView->value], json_decode((string) DB::table('integration_keys')->where('short_code', 'oldshape')->value('permissions'), true));

        $settings = $this->app->make(StoredSettings::class);
        $settings->refresh();
        $this->assertSame(17, $settings->integer(IntegrationSettings::CALL_SECONDS));
        $this->assertSame(23, $settings->integer(IntegrationSettings::FAULT_KEEP_DAYS));
        $this->assertSame('OldShape', $settings->text(FilesSettings::PLUGIN));
        $this->assertSame('OldShape', $settings->text(BackupSettings::DESTINATION));

        $hook = DB::table('hook_outbox')->where('ids->pluginId', $old['plugin'])->sole();
        $this->assertSame(HookName::PluginChanged->value, $hook->name);
        $this->assertSame(['pluginId' => $old['plugin']], json_decode((string) $hook->ids, true));
        $this->assertSame(Capability::MessageTransportInterface->value, json_decode((string) $hook->facts, true)['capability'] ?? null);
        $this->assertSame([HookName::PluginChanged->value], DB::table('hook_deliveries')->where('hook_outbox_id', $hook->id)->pluck('hook_name')->all());
        $kept = $this->app->make(WebhookDeliveries::class)->find($old['delivery']);
        $this->assertNotNull($kept);
        $this->assertNull(HookDelivery::readBody($kept->body), 'The body the old code wrote no longer reads as a hook\'s.');
        $this->assertNull(WebhookDelivery::of($kept, true)->body, 'The log reads the delivery without it.');
        $calls = new FakeOutboundHttp;
        $this->app->instance(OutboundHttp::class, $calls);
        $this->assertNull($this->app->make(WebhookSender::class)->attempt($old['delivery'], 1), 'It is not tried again.');
        $this->assertSame([], $calls->callsTo('https://hooks.example.test/old'), 'It is never posted.');
        $this->assertSame([WebhookDeliveryState::Failed, null], [$this->app->make(WebhookDeliveries::class)->find($old['delivery'])?->state, $this->app->make(WebhookDeliveries::class)->find($old['delivery'])?->nextAttemptAt], 'It is failed for good.');
        $this->assertSame([HookName::PluginChanged->value, 'person.merged'], json_decode((string) DB::table('webhook_subscriptions')->where('address', 'https://hooks.example.test/old')->value('hooks'), true));

        $message = DB::table('messages')->where('plugin_id', $record->id)->first();
        $this->assertSame(['board.pluginSettingsChanged', 'outside-ref-1'], [$message?->notification_key, $message?->outside_message_ref]);
        $this->assertSame(1, DB::table('notification_wordings')->where('notification_key', 'board.pluginSettingsChanged')->count());
        $this->assertSame(1, DB::table('notification_shared_places')->where('notification_key', 'board.pluginSettingsChanged')->where('plugin_id', $record->id)->count());

        $this->assertSame(1, DB::table('queue_item_notes')->where('record_type', QueueRecordType::PluginFault->value)->count());
        $this->assertSame(1, DB::table('queue_item_takes')->where('record_type', QueueRecordType::PluginFault->value)->count());
        $counted = DB::table('queue_items_counted')->where('transport_id', $old['plugin'])->first();
        $this->assertStringContainsString('.pluginFault.', (string) $counted?->item_origin);
        $this->assertStringContainsString('.pluginFault.', (string) $counted?->line_origin);

        $payment = DB::table('payments')->where('reference', 'old-shape-payment')->first();
        $this->assertSame([LedgerPaymentMethod::Plugin->value, $old['plugin']], [$payment?->method, $payment?->plugin]);
        $charge = DB::table('charges')->where('plugin_id', $record->id)->first();
        $this->assertSame([PaymentFailureReason::CompanyFault->value, 'company-charge-1'], [$charge?->failure_reason, $charge?->company_reference]);

        $this->assertSame(['pluginId' => $old['plugin']], ApiTestCase::withoutTags(json_decode((string) DB::table('scheduled_jobs')->where('job', 'imports.mirror')->value('parameters'), true)));
        $context = json_decode((string) DB::table('log_entries')->where('message', 'Old shape.')->value('context'), true);
        $this->assertIsArray($context);
        $this->assertSame([AlertHandler::PLUGIN_LINE, PluginFaults::LOGGED_FAULT_ID, 'systemFaultShownAs', UnfitPluginReports::PLUGIN], array_keys($context));
        $this->assertSame('unfitPlugin', $context['systemFaultShownAs']);
        $this->assertSame(0, DB::table('idempotency_keys')->count());
    }

    /**
     * The names in the catalog that hold the old word, the sign-on library's column left out.
     *
     * @return list<string>
     */
    private function namesHoldingTheOldWord(): array
    {
        return array_values(array_map(static fn (\stdClass $row): string => (string) $row->name, DB::select(<<<'SQL'
            SELECT c.relname AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relname ILIKE '%provider%'
            UNION ALL SELECT conname FROM pg_constraint WHERE conname ILIKE '%provider%'
            UNION ALL SELECT table_name || '.' || column_name FROM information_schema.columns
                WHERE table_schema = 'public' AND column_name ILIKE '%provider%' AND NOT (table_name = 'oauth_clients' AND column_name = 'provider')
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
