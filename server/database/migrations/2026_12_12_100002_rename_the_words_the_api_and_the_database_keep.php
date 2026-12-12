<?php

/*
 * The words a client or the database sees read as the widely used systems read (docs/codingStandards.md,
 * Naming and words), by name alone. An outside system's sale is an external sale, a payment company is the
 * provider, a message's shared place is a destination, an announcement kept in one is pinned there, a
 * directory sync names its chat channel by its id, a sale read from Square names its location, what was
 * tied is linked, an address messages no longer reach is on the suppression list, a role given is granted,
 * the facts of a hook are its details, the people and authorizations a stored response named are the
 * response's, and a URL is a url: `outside_sales` to `external_sales`, `outside_sale_refunds` to
 * `external_sale_refunds`, `company_transactions` to `provider_transactions`, `announcement_persistent_places`
 * to `announcement_pins`, `persistent_place_holdings` to `pinned_destinations`, the three tables of shared
 * places to `broadcast_destinations`, `notification_destinations` and `task_list_destinations`,
 * `do_not_send_addresses` to `suppressed_addresses` and `untied_chat_accounts` to `unlinked_chat_accounts`,
 * with every column, index, constraint and sequence that says so.
 *
 * The names rows hold that the code no longer knows are rewritten, one UPDATE each, since nothing would read
 * them otherwise: the two permission keys a role, a certification or an integration key holds; the types of
 * record a posting to the books keeps; the cause of a recovery case and the reason a charge, a refund or a
 * checkout failed; the source of a membership's span and its corrections; why a saved payment method
 * ended; the mark of what a plugin read in; a task list's posting mode; the two system settings and the two
 * plugin settings that were named for an address or a place, by key alone; the field an import's field map
 * names for a membership's status; the filter, the sort and the grouping a saved view or a report schedule
 * names for it; and the status a recovery case closed with in a hook not yet fanned out. The check
 * constraints that list the old values are made again with the new.
 *
 * It refuses while a job waiting in the job queue names one of the two renamed jobs, since no code after it
 * can work that job. It removes the stored idempotent responses of the operations whose response changed,
 * and empties Laravel's cache. Audit entries keep the names they were written with. It names the old names
 * as plain strings and uses no class of the code. Run again, it finds nothing left to rename.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The jobs whose class was renamed, as a waiting job's payload names them. */
    private const array JOBS = ['AnnounceStandingChanges', 'KeepPersistentPlaces'];

    /** The tables, old name to new. */
    private const array TABLES = [
        'outside_sales' => 'external_sales',
        'outside_sale_refunds' => 'external_sale_refunds',
        'company_transactions' => 'provider_transactions',
        'announcement_persistent_places' => 'announcement_pins',
        'persistent_place_holdings' => 'pinned_destinations',
        'broadcast_shared_places' => 'broadcast_destinations',
        'notification_shared_places' => 'notification_destinations',
        'task_list_shared_places' => 'task_list_destinations',
        'do_not_send_addresses' => 'suppressed_addresses',
        'untied_chat_accounts' => 'unlinked_chat_accounts',
    ];

    /** The columns, by their table's new name: old name to new. */
    private const array COLUMNS = [
        'external_sales' => ['company_reference' => 'provider_reference', 'place' => 'location'],
        'external_sale_refunds' => ['outside_sale_id' => 'external_sale_id'],
        'provider_transactions' => ['company_reference' => 'provider_reference', 'charge_company_reference' => 'charge_provider_reference'],
        'charges' => ['company_reference' => 'provider_reference'],
        'checkouts' => ['company_reference' => 'provider_reference', 'return_address' => 'return_url', 'cancel_address' => 'cancel_url'],
        'disputes' => ['company_reference' => 'provider_reference'],
        'imported_payment_details' => ['company_reference' => 'provider_reference'],
        'legacy_subscriptions' => ['company_reference' => 'provider_reference'],
        'legacy_subscription_reports' => ['company_status' => 'provider_status'],
        'payout_items' => ['company_reference' => 'provider_reference'],
        'payouts' => ['company_reference' => 'provider_reference'],
        'refund_orders' => ['company_reference' => 'provider_reference', 'charge_company_reference' => 'charge_provider_reference'],
        'unmatched_payment_reports' => ['company_reference' => 'provider_reference', 'charge_company_reference' => 'charge_provider_reference'],
        'event_listings' => ['outside_reference' => 'external_reference', 'address' => 'url'],
        'event_links' => ['address' => 'url'],
        'webhook_subscriptions' => ['address' => 'url'],
        'document_versions' => ['link_address' => 'link_url'],
        'messages' => ['outside_message_ref' => 'external_message_ref', 'place' => 'destination'],
        'announcement_pins' => ['place' => 'destination'],
        'pinned_destinations' => ['place' => 'destination'],
        'broadcast_destinations' => ['place' => 'destination'],
        'notification_destinations' => ['place' => 'destination'],
        'task_list_destinations' => ['place' => 'destination'],
        'report_schedules' => ['place' => 'destination', 'place_plugin' => 'destination_plugin'],
        'tasks_counted' => ['place' => 'destination'],
        'directory_syncs' => ['place' => 'channel_reference'],
        'chat_accounts' => ['tied_by' => 'linked_by'],
        'import_links' => ['tied_chat_account' => 'linked_chat_account'],
        'contact_points' => ['not_working_reason' => 'suppression_reason'],
        'idempotency_keys' => ['answered_people' => 'response_people', 'answered_reaches' => 'response_authorizations'],
        'hook_outbox' => ['facts' => 'details'],
        'role_grants' => ['given_by_person_id' => 'granted_by_person_id', 'given_by_integration_key_id' => 'granted_by_integration_key_id'],
        'free_month_grants' => ['given_by_person_id' => 'granted_by_person_id', 'given_by_integration_key_id' => 'granted_by_integration_key_id'],
        'reauthentications' => ['return_address' => 'redirect_uri'],
        'plugin_connection_states' => ['return_address' => 'return_url'],
    ];

    /** The stems in the names of an index, a constraint or a sequence, longest first, by the tables they are of. */
    private const array STEMS = [
        'outside_sale_refunds' => 'external_sale_refunds',
        'outside_sales' => 'external_sales',
        'outside_sale' => 'external_sale',
        'company_transactions' => 'provider_transactions',
        'charge_company_reference' => 'charge_provider_reference',
        'company_reference' => 'provider_reference',
        'announcement_persistent_places' => 'announcement_pins',
        'persistent_place_holdings' => 'pinned_destinations',
        'broadcast_shared_places' => 'broadcast_destinations',
        'notification_shared_places' => 'notification_destinations',
        'task_list_shared_places' => 'task_list_destinations',
        'do_not_send_addresses' => 'suppressed_addresses',
        'untied_chat_accounts' => 'unlinked_chat_accounts',
        'outside_message_ref' => 'external_message_ref',
        'tied_by' => 'linked_by',
        'given_by' => 'granted_by',
    ];

    /** The tables whose own names of an index or a constraint say place for the renamed column, with its new word. */
    private const array PLACE_STEMS = [
        'messages' => 'destination',
        'announcement_pins' => 'destination',
        'broadcast_destinations' => 'destination',
        'notification_destinations' => 'destination',
        'tasks_counted' => 'destination',
        'directory_syncs' => 'channel_reference',
    ];

    /** The permission keys, old to new. */
    private const array PERMISSIONS = [
        'money.outsideSale.view' => 'money.externalSale.view',
        'events.calendarFeed.mine.resetAddress' => 'events.calendarFeed.mine.resetUrl',
    ];

    /** The values rows keep, by table and column: old to new. */
    private const array VALUES = [
        'accounting_postings' => ['record_type' => ['outsideSale' => 'externalSale', 'outsideSaleRefund' => 'externalSaleRefund']],
        'recovery_cases' => ['cause' => ['companyFault' => 'providerFault']],
        'charges' => ['failure_reason' => ['companyFault' => 'providerFault']],
        'refund_orders' => ['failure_reason' => ['companyFault' => 'providerFault']],
        'checkouts' => ['failure_reason' => ['companyFault' => 'providerFault']],
        'membership_periods' => ['recorded_by' => ['companyPayments' => 'providerPayments']],
        'membership_period_corrections' => ['recorded_by' => ['companyPayments' => 'providerPayments']],
        'payment_methods' => ['end_reason' => ['removedAtCompany' => 'removedAtProvider']],
        'read_in_marks' => ['type' => ['outsidePayments' => 'externalPayments']],
        'task_lists' => ['posting_mode' => ['alertPlace' => 'alertDestination']],
        'settings' => ['name' => ['frontendAddress' => 'frontendUrl', 'alertPlace' => 'alertDestination']],
        'plugin_settings' => ['key' => ['callAddress' => 'webhookUrl', 'signingCertificateAddress' => 'signingCertUrl']],
    ];

    /** The check constraints that list values, made again with the new: by table, name, column and values. */
    private const array CHECKS = [
        'recovery_cases' => ['recovery_cases_cause', 'cause', ['tryAgainLater', 'neverWorks', 'payerMustAct', 'providerFault', 'noSavedMethod', 'subscriptionNotPaid', 'invoiceNotPaid']],
        'membership_periods' => ['membership_periods_source_known', 'recorded_by', ['payment', 'import', 'assignment', 'invoices', 'providerPayments']],
        'task_lists' => ['task_lists_posting_mode_known', 'posting_mode', ['none', 'dailySummary', 'eachItem', 'alertDestination']],
    ];

    /** The operations whose response changed, so a stored response of one is not given again. */
    private const array CHANGED_RESPONSES = [
        'assignItem', 'assignMembership', 'changeEventRegistrationPricingLevel', 'completeCheckout',
        'confirmRefundOrder', 'correctPersonEarning', 'createBroadcast', 'createCertificationDocument',
        'createCourse', 'createDocument', 'createEvent', 'createReportSchedule', 'giveFreeMonths',
        'orderRefund', 'payInvoiceWithSavedMethod', 'postAnnouncement', 'publishDocumentVersion',
        'recordPersonPayment', 'registerForEvent', 'registerPersonForEvent', 'renewRecurringItem',
        'repeatEvent', 'replacePaymentMethod', 'retryCheckout', 'savePaymentMethod', 'scheduleClass',
        'sendRecoveryCaseReminder', 'settleChargeByHand', 'settleRefundByHand', 'startCheckout',
        'startPurchaseCheckout', 'takeItem', 'voidPersonPayment',
    ];

    /**
     * Refuse while a waiting job names a renamed job, rename the tables and what they hold, and rewrite the
     * names held in rows.
     *
     * @throws RuntimeException While a job waiting in the job queue names a renamed job.
     */
    public function up(): void
    {
        $named = implode(' OR ', array_map(static fn (string $job): string => "payload LIKE '%{$job}%'", self::JOBS));
        $waiting = (int) DB::scalar("SELECT count(*) FROM jobs WHERE {$named}");
        if ($waiting > 0) {
            throw new RuntimeException("The job queue holds {$waiting} job(s) that name a job by its old name, which no code after this migration can work. Let the workers work them on the code before it, then upgrade again.");
        }
        foreach (self::TABLES as $old => $new) {
            if ($this->tableExists($old)) {
                DB::statement("ALTER TABLE {$old} RENAME TO {$new}");
            }
        }
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $old => $new) {
                if ($this->columnExists($table, $old)) {
                    DB::statement("ALTER TABLE {$table} RENAME COLUMN {$old} TO {$new}");
                }
            }
        }
        $this->renameIndexesAndConstraints();

        foreach (self::CHECKS as $table => [$name]) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$name}");
        }
        foreach (self::VALUES as $table => $columns) {
            foreach ($columns as $column => $values) {
                foreach ($values as $old => $new) {
                    DB::update("UPDATE {$table} SET {$column} = ? WHERE {$column} = ?", [$new, $old]);
                }
            }
        }
        foreach (self::CHECKS as $table => [$name, $column, $values]) {
            $list = implode(', ', array_map(static fn (string $value): string => "'{$value}'", $values));
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$column} IN ({$list}))");
        }

        foreach (self::PERMISSIONS as $old => $new) {
            DB::update('UPDATE role_permissions SET permission = ? WHERE permission = ?', [$new, $old]);
            DB::update('UPDATE certification_permissions SET permission = ? WHERE permission = ?', [$new, $old]);
            // An integration key holds its permissions as a list of keys.
            DB::update('UPDATE integration_keys SET permissions = replace(permissions::text, ?, ?)::jsonb WHERE permissions::text LIKE ?', ['"'.$old.'"', '"'.$new.'"', '%"'.$old.'"%']);
        }

        // An import's field map, a plugin's setting of JSON, names the field of a membership's status.
        DB::update(<<<'SQL'
            UPDATE plugin_settings SET value = jsonb_set(value::jsonb #- '{memberships,standing}', '{memberships,status}', value::jsonb -> 'memberships' -> 'standing')::text
            WHERE key = 'fieldMap' AND value IS NOT NULL AND pg_input_is_valid(value, 'jsonb')
                AND jsonb_typeof(value::jsonb -> 'memberships') = 'object' AND jsonb_exists(value::jsonb -> 'memberships', 'standing')
            SQL);
        // A saved view and a report schedule name the filter, the sort and the grouping.
        foreach (['saved_views', 'report_schedules'] as $table) {
            DB::update("UPDATE {$table} SET parameters = jsonb_set(parameters #- '{standing}', '{status}', parameters -> 'standing') WHERE jsonb_typeof(parameters) = 'object' AND jsonb_exists(parameters, 'standing')");
            DB::update("UPDATE {$table} SET sort = 'status' WHERE sort = 'standing'");
            DB::update("UPDATE {$table} SET sort = '-status' WHERE sort = '-standing'");
            DB::update("UPDATE {$table} SET group_by = 'status' WHERE group_by = 'standing'");
        }
        // A hook not fanned out yet keeps the status a recovery case closed with.
        DB::update("UPDATE hook_outbox SET details = jsonb_set(details #- '{standing}', '{status}', details -> 'standing') WHERE name = 'recoveryCase.closed' AND fanned_out_at IS NULL AND jsonb_exists(details, 'standing')");

        DB::table('idempotency_keys')->whereIn('operation_id', self::CHANGED_RESPONSES)->delete();
        DB::statement('DELETE FROM cache');
    }

    /**
     * Whether a table is there.
     *
     * @param  string  $table  The table.
     */
    private function tableExists(string $table): bool
    {
        return (bool) DB::scalar('SELECT EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ?)', [$table]);
    }

    /**
     * Whether a column is there.
     *
     * @param  string  $table  The table.
     * @param  string  $column  The column.
     */
    private function columnExists(string $table, string $column): bool
    {
        return (bool) DB::scalar('SELECT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?)', [$table, $column]);
    }

    /**
     * Rename each constraint, then each index and sequence left, of the tables whose names or columns moved,
     * whose name holds an old stem, or says place for a column that is no place any more. A constraint's
     * index takes its constraint's new name.
     */
    private function renameIndexesAndConstraints(): void
    {
        $tables = array_values(array_unique([...array_values(self::TABLES), ...array_keys(self::COLUMNS)]));
        $list = implode(', ', array_map(static fn (string $table): string => "'{$table}'", $tables));
        $rename = static function (string $table, string $name): string {
            $renamed = str_replace(array_keys(self::STEMS), array_values(self::STEMS), $name);
            if (isset(self::PLACE_STEMS[$table])) {
                $renamed = (string) preg_replace('/(?<=_)place(?=_|$)/', self::PLACE_STEMS[$table], $renamed);
            }

            return substr($renamed, 0, 63);
        };

        foreach (DB::select("SELECT conrelid::regclass::text AS table_name, conname FROM pg_constraint WHERE conrelid::regclass::text IN ({$list})") as $row) {
            $new = $rename($row->table_name, $row->conname);
            if ($new !== $row->conname) {
                DB::statement("ALTER TABLE {$row->table_name} RENAME CONSTRAINT {$row->conname} TO {$new}");
            }
        }
        foreach (DB::select("SELECT tablename, indexname FROM pg_indexes WHERE schemaname = current_schema() AND tablename IN ({$list})") as $row) {
            $new = $rename($row->tablename, $row->indexname);
            if ($new !== $row->indexname) {
                DB::statement("ALTER INDEX {$row->indexname} RENAME TO {$new}");
            }
        }
        foreach (self::TABLES as $old => $new) {
            if ((bool) DB::scalar('SELECT EXISTS (SELECT 1 FROM pg_sequences WHERE schemaname = current_schema() AND sequencename = ?)', ["{$old}_id_seq"])) {
                DB::statement("ALTER SEQUENCE {$old}_id_seq RENAME TO {$new}_id_seq");
            }
        }
    }
};
