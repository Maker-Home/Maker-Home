<?php

/*
 * What the code called a provider is a plugin (`docs/reference/glossary.md`): the installable folder that
 * connects an outside system. This renames the database's own names and the stored values that held the
 * old word, so the code that reads them by their new names finds them. It names the old names as plain
 * strings and uses no class whose name changed with them.
 *
 * In order, all in the one transaction of the upgrade:
 *
 * 1. It refuses while the job queue holds a job that names the old word, by its class, its fields or its
 *    queue: no code after the rename can work one. The workers empty the queue on the old code first. A
 *    fresh install has none.
 * 2. It renames the four tables and their sequences, the columns that name a plugin (`plugin_id`), the
 *    payment company's id for a charge (`charges.company_reference`), the outside system's id for a
 *    message (`messages.outside_message_ref`) and the plugin a payment came through (`payments.plugin`),
 *    and every constraint and index whose name holds one of them, each to the name Laravel gives for the
 *    new table and columns. A name longer than PostgreSQL keeps is cut at 63 characters as it was, so a
 *    later migration that names it by its columns finds it. `oauth_clients.provider` is the sign-on
 *    library's own column and is not touched.
 * 3. It rewrites the catalogue's values that held the word wherever a row stores one: the three
 *    permission keys, four settings' names, the hook `plugin.changed` with its payload's id and
 *    capability, the board's notification key, the queue record kind of a plugin's fault, a payment's
 *    method, a charge's failure at the payment company (`companyFault`), the mirror import's parameter,
 *    and the keys of the stored log that the system faults queue reads. Each is one statement that
 *    changes nothing where no row matches.
 * 4. It encrypts the plugins' secret settings and store secrets again, read under the key purposes
 *    `providerSettings` and `providerStoreSecrets` and written under `pluginSettings` and
 *    `pluginStoreSecrets`. A value it cannot read stops the upgrade.
 * 5. It empties the kept answers of idempotent calls, which hold answers in the old shape.
 *
 * These are the migration's own statements, as earlier changes of data were, and write no audit entry:
 * the trail keeps every entry written before as it was, under the old names. Each plugin's manifest has
 * new text, so a plugin in use waits after the upgrade for an admin to give it its state again
 * (`mh plugins waiting`). An item of the system faults queue already posted to a chat place may be posted
 * there once more, since what keeps a post from being sent twice is a digest of its old origin.
 */

declare(strict_types=1);

use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\UnreadableSecret;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var array<string, string> The tables, old name to new. */
    private const array TABLES = [
        'providers' => 'plugins',
        'provider_settings' => 'plugin_settings',
        'provider_store_entries' => 'plugin_store_entries',
        'provider_faults' => 'plugin_faults',
    ];

    /** @var list<string> The tables, by their new names, whose `provider_id` becomes `plugin_id`. */
    private const array PLUGIN_COLUMNS = [
        'plugin_settings', 'plugin_store_entries', 'plugin_faults', 'charges', 'chat_accounts', 'import_links', 'import_runs',
        'incoming_webhooks', 'messages', 'notification_shared_places', 'payment_methods', 'queue_shared_places', 'stored_files',
        'untied_chat_accounts',
    ];

    /** @var list<array{0: string, 1: string, 2: string}> The other columns: table (new name), old column, new column. */
    private const array OTHER_COLUMNS = [
        ['messages', 'provider_message_ref', 'outside_message_ref'],
        ['payments', 'provider', 'plugin'],
        ['charges', 'provider_reference', 'company_reference'],
    ];

    /** @var array<string, array<string, string>> The constraints, by the table's new name, old name to new. */
    private const array CONSTRAINTS = [
        'plugins' => [
            'providers_pkey' => 'plugins_pkey',
            'providers_name_unique' => 'plugins_name_unique',
            'providers_public_id_unique' => 'plugins_public_id_unique',
        ],
        'plugin_settings' => [
            'provider_settings_pkey' => 'plugin_settings_pkey',
            'provider_settings_public_id_unique' => 'plugin_settings_public_id_unique',
            'provider_settings_provider_id_foreign' => 'plugin_settings_plugin_id_foreign',
            'provider_settings_provider_id_key_unique' => 'plugin_settings_plugin_id_key_unique',
        ],
        'plugin_store_entries' => [
            'provider_store_entries_pkey' => 'plugin_store_entries_pkey',
            'provider_store_entries_public_id_unique' => 'plugin_store_entries_public_id_unique',
            'provider_store_entries_provider_id_foreign' => 'plugin_store_entries_plugin_id_foreign',
            'provider_store_entries_provider_id_key_unique' => 'plugin_store_entries_plugin_id_key_unique',
            'provider_store_entries_one_value' => 'plugin_store_entries_one_value',
        ],
        'plugin_faults' => [
            'provider_faults_pkey' => 'plugin_faults_pkey',
            'provider_faults_public_id_unique' => 'plugin_faults_public_id_unique',
            'provider_faults_provider_id_foreign' => 'plugin_faults_plugin_id_foreign',
        ],
        'charges' => ['charges_provider_id_foreign' => 'charges_plugin_id_foreign'],
        'chat_accounts' => [
            'chat_accounts_provider_id_foreign' => 'chat_accounts_plugin_id_foreign',
            'chat_accounts_person_id_provider_id_unique' => 'chat_accounts_person_id_plugin_id_unique',
            'chat_accounts_provider_id_account_unique' => 'chat_accounts_plugin_id_account_unique',
        ],
        'import_links' => [
            'import_links_provider_id_foreign' => 'import_links_plugin_id_foreign',
            'import_links_provider_id_kind_source_reference_unique' => 'import_links_plugin_id_kind_source_reference_unique',
        ],
        'import_runs' => ['import_runs_provider_id_foreign' => 'import_runs_plugin_id_foreign'],
        'incoming_webhooks' => [
            'incoming_webhooks_provider_id_foreign' => 'incoming_webhooks_plugin_id_foreign',
            'incoming_webhooks_provider_id_sender_call_id_unique' => 'incoming_webhooks_plugin_id_sender_call_id_unique',
        ],
        'messages' => ['messages_provider_id_foreign' => 'messages_plugin_id_foreign'],
        'notification_shared_places' => [
            'notification_shared_places_provider_id_foreign' => 'notification_shared_places_plugin_id_foreign',
            // Laravel's name for the unique key over notification_key, plugin_id and place, cut at 63 as the old one was.
            'notification_shared_places_notification_key_provider_id_place_u' => 'notification_shared_places_notification_key_plugin_id_place_uni',
        ],
        'payment_methods' => ['payment_methods_provider_id_foreign' => 'payment_methods_plugin_id_foreign'],
        'queue_shared_places' => ['queue_shared_places_provider_id_foreign' => 'queue_shared_places_plugin_id_foreign'],
        'stored_files' => [
            'stored_files_provider_id_foreign' => 'stored_files_plugin_id_foreign',
            'stored_files_provider_id_location_unique' => 'stored_files_plugin_id_location_unique',
        ],
        'untied_chat_accounts' => [
            'untied_chat_accounts_provider_id_foreign' => 'untied_chat_accounts_plugin_id_foreign',
            'untied_chat_accounts_person_id_provider_id_account_unique' => 'untied_chat_accounts_person_id_plugin_id_account_unique',
        ],
    ];

    /** @var array<string, string> The indexes that are no constraint's, old name to new. */
    private const array INDEXES = [
        'charges_provider_id_index' => 'charges_plugin_id_index',
        'chat_accounts_provider_id_index' => 'chat_accounts_plugin_id_index',
        'import_runs_provider_id_state_index' => 'import_runs_plugin_id_state_index',
        'incoming_webhooks_provider_id_record_key_id_index' => 'incoming_webhooks_plugin_id_record_key_id_index',
        'messages_provider_id_index' => 'messages_plugin_id_index',
        'messages_provider_message_ref_index' => 'messages_outside_message_ref_index',
        'notification_shared_places_provider_id_index' => 'notification_shared_places_plugin_id_index',
        'payment_methods_provider_id_index' => 'payment_methods_plugin_id_index',
        'provider_faults_occurred_at_index' => 'plugin_faults_occurred_at_index',
        'provider_faults_provider_id_id_index' => 'plugin_faults_plugin_id_id_index',
        'queue_shared_places_provider_id_index' => 'queue_shared_places_plugin_id_index',
        'untied_chat_accounts_provider_id_index' => 'untied_chat_accounts_plugin_id_index',
    ];

    /** @var array<string, string> The capability keys, old to new. */
    private const array CAPABILITIES = [
        'paymentProvider' => 'paymentInterface',
        'messageTransport' => 'messageTransportInterface',
        'eventPublisher' => 'eventPublisherInterface',
        'importSource' => 'importSourceInterface',
        'storageProvider' => 'storageInterface',
        'challengeProvider' => 'challengeInterface',
        'backupDestination' => 'backupDestinationInterface',
        'learningProvider' => 'learningInterface',
        'accessController' => 'accessControllerInterface',
        'accountingExporter' => 'accountingExporterInterface',
        'agreementSigner' => 'agreementSignerInterface',
    ];

    /** @var array<string, string> The settings' names, old to new. */
    private const array SETTINGS = [
        'providerCallSeconds' => 'pluginCallSeconds',
        'providerFaultKeepDays' => 'pluginFaultKeepDays',
        'filesStorageProvider' => 'filesStoragePlugin',
        'backupDestinationProvider' => 'backupDestinationPlugin',
    ];

    /** @var array<string, string> The keys of the stored log's context, as written there, old to new. */
    private const array LOG_KEYS = [
        '"loggedByProvider":' => '"loggedByPlugin":',
        '"providerFaultId":' => '"pluginFaultId":',
        '"unfitProvider"' => '"unfitPlugin"',
    ];

    /** @var list<array{0: string, 1: string, 2: string}> The secrets encrypted again: table (new name), old purpose, new purpose. */
    private const array SECRETS = [
        ['plugin_settings', 'providerSettings', 'pluginSettings'],
        ['plugin_store_entries', 'providerStoreSecrets', 'pluginStoreSecrets'],
    ];

    /**
     * Refuse while a job names the old word, then rename, rewrite the values, encrypt the secrets again
     * and empty the kept answers.
     *
     * @throws RuntimeException While the job queue holds a job under the old names, or when a secret
     *                          cannot be read under its old purpose.
     */
    public function up(): void
    {
        $waiting = (int) DB::scalar("SELECT count(*) FROM jobs WHERE payload ILIKE '%provider%' OR queue ILIKE '%provider%'");
        if ($waiting > 0) {
            throw new RuntimeException("The job queue holds {$waiting} job(s) under the old names, which no code after this migration can work. Let the workers empty the queue on the code before it, then upgrade again.");
        }

        foreach (self::TABLES as $old => $new) {
            DB::statement("ALTER TABLE {$old} RENAME TO {$new}");
            DB::statement("ALTER SEQUENCE {$old}_id_seq RENAME TO {$new}_id_seq");
        }
        foreach (self::PLUGIN_COLUMNS as $table) {
            DB::statement("ALTER TABLE {$table} RENAME COLUMN provider_id TO plugin_id");
        }
        foreach (self::OTHER_COLUMNS as [$table, $old, $new]) {
            DB::statement("ALTER TABLE {$table} RENAME COLUMN {$old} TO {$new}");
        }
        foreach (self::CONSTRAINTS as $table => $names) {
            foreach ($names as $old => $new) {
                DB::statement("ALTER TABLE {$table} RENAME CONSTRAINT {$old} TO {$new}");
            }
        }
        foreach (self::INDEXES as $old => $new) {
            DB::statement("ALTER INDEX {$old} RENAME TO {$new}");
        }

        $this->rewriteValues();
        foreach (self::SECRETS as [$table, $oldPurpose, $newPurpose]) {
            $this->encryptAgain($table, new KeyPurpose($oldPurpose, 1), new KeyPurpose($newPurpose, 1));
        }

        DB::statement('DELETE FROM idempotency_keys');
    }

    /**
     * Rewrite every stored value that held the old word, each by one statement.
     */
    private function rewriteValues(): void
    {
        foreach (['view', 'manage', 'changeKeys'] as $action) {
            DB::update('UPDATE role_permissions_apart SET permission = ? WHERE permission = ?', ["system.plugin.{$action}", "system.provider.{$action}"]);
        }
        DB::update("UPDATE integration_keys SET permissions = replace(permissions::text, '\"system.provider.', '\"system.plugin.')::jsonb WHERE permissions::text LIKE '%\"system.provider.%'");

        foreach (self::SETTINGS as $old => $new) {
            DB::update('UPDATE settings SET name = ? WHERE name = ?', [$new, $old]);
        }

        DB::update("UPDATE hook_outbox SET name = 'plugin.changed' WHERE name = 'provider.changed'");
        DB::update("UPDATE hook_outbox SET ids = (ids - 'providerId') || jsonb_build_object('pluginId', ids->'providerId') WHERE name = 'plugin.changed' AND ids->'providerId' IS NOT NULL");
        foreach (self::CAPABILITIES as $old => $new) {
            DB::update("UPDATE hook_outbox SET facts = jsonb_set(facts, '{capability}', to_jsonb(?::text)) WHERE name = 'plugin.changed' AND facts->>'capability' = ?", [$new, $old]);
        }
        DB::update("UPDATE hook_deliveries SET hook_name = 'plugin.changed' WHERE hook_name = 'provider.changed'");
        DB::update("UPDATE webhook_subscriptions SET hooks = replace(hooks::text, '\"provider.changed\"', '\"plugin.changed\"')::jsonb WHERE hooks::text LIKE '%\"provider.changed\"%'");

        foreach (['messages', 'notification_wordings', 'notification_shared_places'] as $table) {
            DB::update("UPDATE {$table} SET notification_key = 'board.pluginSettingsChanged' WHERE notification_key = 'board.providerSettingsChanged'");
        }

        foreach (['queue_item_takes', 'queue_item_notes'] as $table) {
            DB::update("UPDATE {$table} SET record_kind = 'pluginFault' WHERE record_kind = 'providerFault'");
        }
        DB::update("UPDATE queue_items_counted SET item_origin = replace(item_origin, '.providerFault.', '.pluginFault.') WHERE item_origin LIKE '%.providerFault.%'");
        DB::update("UPDATE queue_items_counted SET line_origin = replace(line_origin, '.providerFault.', '.pluginFault.') WHERE line_origin LIKE '%.providerFault.%'");

        DB::update("UPDATE payments SET method = 'plugin' WHERE method = 'provider'");
        DB::update("UPDATE charges SET failure_reason = 'companyFault' WHERE failure_reason = 'providerFault'");

        DB::update("UPDATE scheduled_jobs SET parameters = replace(parameters, '\"providerId\":', '\"pluginId\":') WHERE parameters LIKE '%\"providerId\":%'");

        foreach (self::LOG_KEYS as $old => $new) {
            DB::update('UPDATE log_entries SET context = replace(context, ?, ?) WHERE position(? in context) > 0', [$old, $new, $old]);
        }
    }

    /**
     * Encrypt every secret of a table again under its new purpose, read under its old one.
     *
     * @param  string  $table  The table, by its new name, whose `encrypted_value` holds the secrets.
     * @param  KeyPurpose  $old  The purpose they were encrypted under.
     * @param  KeyPurpose  $new  The purpose they are encrypted under now.
     *
     * @throws RuntimeException When a value cannot be read under the old purpose.
     */
    private function encryptAgain(string $table, KeyPurpose $old, KeyPurpose $new): void
    {
        $keyring = app(Keyring::class);
        foreach (DB::table($table)->whereNotNull('encrypted_value')->orderBy('id')->get(['id', 'encrypted_value']) as $row) {
            try {
                $plain = $keyring->decrypt($old, (string) $row->encrypted_value);
            } catch (UnreadableSecret $failure) {
                throw new RuntimeException("The secret of row {$row->id} of {$table} cannot be read under the key purpose {$old->name}: ".$failure->getMessage(), 0, $failure);
            }
            DB::update("UPDATE {$table} SET encrypted_value = ? WHERE id = ?", [$keyring->encrypt($new, $plain), $row->id]);
        }
    }
};
