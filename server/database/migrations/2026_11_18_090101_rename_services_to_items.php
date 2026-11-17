<?php

/*
 * A service becomes an item, by name alone (docs/design.md D307, POR-20). What a person takes beyond dues
 * and classes is an item of the Store, so every table, column, index, constraint and sequence that says
 * service says item, and every name a row holds of the part's catalogue entries is rewritten to the new
 * name: permission keys, settings, notice keys and the sequence of recovery, hook names, the queue's key
 * and its type of record, report keys, the scheduled job's key, the charge's origin, and the type of line
 * on invoice lines, recovery cases, the tax table, discount codes and purchase lines (`serviceTerm` to
 * `itemTerm`, a name alone, which D307 allows once). No row is added or removed, and no amount, day or
 * person changes. Audit entries, the origin keys already written and the hooks already delivered keep
 * the names they were written with.
 *
 * The tables: `services` to `items`, `service_terms` to `item_prices`, `service_units` to `item_units`,
 * `service_holdings` to `recurring_items`, `service_holding_periods` to `recurring_item_periods`,
 * `service_announcements` to `item_announcements` and `service_waitlist_entries` to
 * `item_waitlist_entries`. The columns: `service_id` to `item_id`, `service_term_id` to `item_price_id`,
 * `service_unit_id` to `item_unit_id` and `service_holding_id` to `recurring_item_id`, `unit_releases`
 * included. Each index, constraint and sequence of those tables whose name says service is renamed by
 * the same stems.
 *
 * It refuses while the job queue holds any job, since a waiting job names classes the code no longer
 * has: the workers empty the queue on the code before it, and a fresh install has none. It empties the
 * kept answers of idempotent calls and Laravel's cache, which hold the old names. It names the old names
 * as plain strings and uses no class of the code.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The tables, old name to new. */
    private const array TABLES = [
        'services' => 'items',
        'service_terms' => 'item_prices',
        'service_units' => 'item_units',
        'service_holdings' => 'recurring_items',
        'service_holding_periods' => 'recurring_item_periods',
        'service_announcements' => 'item_announcements',
        'service_waitlist_entries' => 'item_waitlist_entries',
    ];

    /** The columns, by their table's new name: old name to new. */
    private const array COLUMNS = [
        'item_prices' => ['service_id' => 'item_id'],
        'item_units' => ['service_id' => 'item_id'],
        'recurring_items' => ['service_id' => 'item_id', 'service_term_id' => 'item_price_id', 'service_unit_id' => 'item_unit_id'],
        'recurring_item_periods' => ['service_holding_id' => 'recurring_item_id'],
        'item_announcements' => ['service_holding_id' => 'recurring_item_id'],
        'item_waitlist_entries' => ['service_id' => 'item_id', 'service_holding_id' => 'recurring_item_id'],
        'unit_releases' => ['service_unit_id' => 'item_unit_id', 'service_holding_id' => 'recurring_item_id'],
    ];

    /** The names rows hold that are a whole value: table, column, old value, new value. */
    private const array VALUES = [
        ['role_permissions_apart', 'permission', 'members.serviceHolding.view', 'members.recurringItem.view'],
        ['role_permissions_apart', 'permission', 'members.serviceHolding.list', 'members.recurringItem.list'],
        ['role_permissions_apart', 'permission', 'members.serviceHolding.take', 'members.recurringItem.take'],
        ['role_permissions_apart', 'permission', 'members.serviceHolding.assign', 'members.recurringItem.assign'],
        ['role_permissions_apart', 'permission', 'members.serviceUnit.view', 'members.itemUnit.view'],
        ['role_permissions_apart', 'permission', 'members.serviceUnit.manage', 'members.itemUnit.manage'],
        ['role_permissions_apart', 'permission', 'members.serviceWaitlist.join', 'members.itemWaitlist.join'],
        ['role_permissions_apart', 'permission', 'members.serviceWaitlist.view', 'members.itemWaitlist.view'],
        ['role_permissions_apart', 'permission', 'members.serviceWaitlist.leave', 'members.itemWaitlist.leave'],
        ['role_permissions_apart', 'permission', 'money.service.manage', 'money.item.manage'],
        ['settings', 'name', 'serviceExpiringNoticeDays', 'itemExpiringNoticeDays'],
        ['settings', 'name', 'serviceWaitlistOfferSeconds', 'itemWaitlistOfferSeconds'],
        ['hook_outbox', 'name', 'service.started', 'recurringItem.started'],
        ['hook_outbox', 'name', 'service.renewed', 'recurringItem.renewed'],
        ['hook_outbox', 'name', 'service.expiring', 'recurringItem.expiring'],
        ['hook_outbox', 'name', 'service.expired', 'recurringItem.expired'],
        ['hook_outbox', 'name', 'service.ended', 'recurringItem.ended'],
        ['hook_outbox', 'name', 'service.waitlistOffered', 'item.waitlistOffered'],
        ['queues', 'queue_key', 'expiredServices', 'expiredItems'],
        ['queue_item_takes', 'queue_key', 'expiredServices', 'expiredItems'],
        ['queue_item_notes', 'queue_key', 'expiredServices', 'expiredItems'],
        ['queue_items_counted', 'queue_key', 'expiredServices', 'expiredItems'],
        ['queue_item_takes', 'record_type', 'serviceHolding', 'recurringItem'],
        ['queue_item_notes', 'record_type', 'serviceHolding', 'recurringItem'],
        ['charges', 'origin', 'serviceTaken', 'itemTaken'],
        ['recovery_cases', 'type', 'serviceTerm', 'itemTerm'],
        ['line_type_tax_classes', 'line_type', 'serviceTerm', 'itemTerm'],
        ['discount_codes', 'line_type', 'serviceTerm', 'itemTerm'],
        ['purchase_lines', 'type', 'serviceTerm', 'itemTerm'],
        ['scheduled_jobs', 'job', 'services.offerServiceUnits', 'items.offerItemUnits'],
        ['scheduler_runs', 'job', 'services.offerServiceUnits', 'items.offerItemUnits'],
    ];

    /** The report keys, old to new. */
    private const array REPORTS = [
        'serviceHoldingsByState' => 'recurringItemsByState',
        'expiredServiceUnits' => 'expiredItemUnits',
        'servicesExpiringSoon' => 'itemsExpiringSoon',
        'serviceUnitsByService' => 'itemUnitsByItem',
    ];

    /** The tables that keep a report's key. */
    private const array REPORT_TABLES = ['saved_views', 'report_schedules', 'report_runs', 'exports'];

    /** The tables that keep a notice's key. */
    private const array NOTICE_TABLES = ['notification_wordings', 'notification_preferences', 'notification_shared_places'];

    /**
     * Refuse while a job waits, rename the tables and what they hold, then rewrite the names held in rows.
     *
     * @throws RuntimeException While the job queue holds a job.
     */
    public function up(): void
    {
        $waiting = (int) DB::scalar('SELECT count(*) FROM jobs');
        if ($waiting > 0) {
            throw new RuntimeException("The job queue holds {$waiting} job(s) under the old names, which no code after this migration can work. Let the workers empty the queue on the code before it, then upgrade again.");
        }
        foreach (self::TABLES as $old => $new) {
            DB::statement("ALTER TABLE {$old} RENAME TO {$new}");
        }
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $old => $new) {
                DB::statement("ALTER TABLE {$table} RENAME COLUMN {$old} TO {$new}");
            }
        }
        $this->renameIndexesAndConstraints([...array_values(self::TABLES), 'unit_releases']);

        foreach (self::VALUES as [$table, $column, $old, $new]) {
            DB::update("UPDATE {$table} SET {$column} = ? WHERE {$column} = ?", [$new, $old]);
        }
        // The one change to rows of the ledger, which D307 allows once: the type on invoice lines already
        // written, a name alone. The guard that keeps the ledger added to only stands aside for this one
        // statement, inside the upgrade's transaction, and stands again before anything else runs.
        DB::statement('ALTER TABLE invoice_lines DISABLE TRIGGER ledger_invoice_lines_only_added');
        DB::update("UPDATE invoice_lines SET type = 'itemTerm' WHERE type = 'serviceTerm'");
        DB::statement('ALTER TABLE invoice_lines ENABLE TRIGGER ledger_invoice_lines_only_added');
        foreach (self::REPORTS as $old => $new) {
            foreach (self::REPORT_TABLES as $table) {
                DB::update("UPDATE {$table} SET report_key = ? WHERE report_key = ?", [$new, $old]);
            }
        }
        // A report's column `service` is now `item`, where a saved view or a schedule groups by it.
        foreach (['saved_views', 'report_schedules', 'report_runs'] as $table) {
            DB::update("UPDATE {$table} SET group_by = 'item' WHERE group_by = 'service' AND report_key IN (?, ?, ?, ?)", array_values(self::REPORTS));
        }
        // A notice's key, a step of the sequence of recovery among them, and the sequence a step was sent in.
        foreach (self::NOTICE_TABLES as $table) {
            DB::statement("UPDATE {$table} SET notification_key = regexp_replace(notification_key, '^service\\.', 'item.') WHERE notification_key ~ '^service\\.'");
            DB::statement("UPDATE {$table} SET notification_key = regexp_replace(notification_key, '^recovery\\.service(?![A-Za-z0-9])', 'recovery.item') WHERE notification_key ~ '^recovery\\.service(?![A-Za-z0-9])'");
        }
        DB::statement("UPDATE notification_step_sends SET sequence_key = 'recovery.item' WHERE sequence_key = 'recovery.service'");
        // A subscription's chosen hooks, each by its new name.
        DB::statement(<<<'SQL'
            UPDATE webhook_subscriptions SET hooks = (
                SELECT jsonb_agg(CASE
                    WHEN name IN ('service.started', 'service.renewed', 'service.expiring', 'service.expired', 'service.ended') THEN to_jsonb(regexp_replace(name, '^service\.', 'recurringItem.'))
                    WHEN name = 'service.waitlistOffered' THEN to_jsonb('item.waitlistOffered'::text)
                    ELSE to_jsonb(name) END ORDER BY position)
                FROM jsonb_array_elements_text(hooks) WITH ORDINALITY AS chosen(name, position))
            WHERE jsonb_typeof(hooks) = 'array' AND hooks::text LIKE '%"service.%'
            SQL);
        // A hook not yet delivered carries its ids and facts by the new names.
        foreach (['ids', 'facts', 'changed_fields'] as $column) {
            DB::statement(<<<SQL
                UPDATE hook_outbox SET {$column} = (
                    SELECT jsonb_object_agg(regexp_replace(regexp_replace(key, '^serviceHolding', 'recurringItem'), '^service', 'item'), value)
                    FROM jsonb_each({$column}))
                WHERE name IN ('recurringItem.started', 'recurringItem.renewed', 'recurringItem.expiring', 'recurringItem.expired', 'recurringItem.ended', 'item.waitlistOffered')
                    AND jsonb_typeof({$column}) = 'object' AND {$column} <> '{}'::jsonb
                SQL);
        }
        DB::statement('DELETE FROM idempotency_keys');
        DB::statement('DELETE FROM cache');
    }

    /**
     * Rename each constraint, then each index and sequence left, of the tables named, whose name says
     * service: `service_holding` to `recurring_item`, `service_term` to `item_price`, then `service` to
     * `item`. A constraint's index takes its constraint's new name.
     *
     * @param  list<string>  $tables  The tables, by their new names.
     */
    private function renameIndexesAndConstraints(array $tables): void
    {
        $list = implode(', ', array_map(static fn (string $table): string => "'{$table}'", $tables));
        $rename = static fn (string $name): string => str_replace(['service_holding', 'service_term', 'service'], ['recurring_item', 'item_price', 'item'], $name);

        foreach (DB::select("SELECT conrelid::regclass::text AS table_name, conname FROM pg_constraint WHERE conrelid::regclass::text IN ({$list}) AND conname LIKE '%service%'") as $row) {
            $new = $rename($row->conname);
            DB::statement("ALTER TABLE {$row->table_name} RENAME CONSTRAINT {$row->conname} TO {$new}");
        }
        foreach (DB::select("SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() AND tablename IN ({$list}) AND indexname LIKE '%service%'") as $row) {
            $new = $rename($row->indexname);
            DB::statement("ALTER INDEX {$row->indexname} RENAME TO {$new}");
        }
        foreach (DB::select("SELECT sequencename FROM pg_sequences WHERE schemaname = current_schema() AND sequencename LIKE 'service%'") as $row) {
            $new = $rename($row->sequencename);
            DB::statement("ALTER SEQUENCE {$row->sequencename} RENAME TO {$new}");
        }
    }
};
