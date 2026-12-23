<?php

/*
 * The word is type, never kind, and a thing is called by the name widely used systems give it
 * (`docs/reference/glossary.md`). This renames the database's own names that held the old words, so the
 * code that reads them by their new names finds them. It names the old names as plain strings and uses
 * no class of the code.
 *
 * In order, all in the one transaction of the upgrade:
 *
 * 1. It refuses while the job queue holds any job: a waiting job names classes the code no longer has.
 *    The workers empty the queue on the code before it. A fresh install has none.
 * 2. It renames the one table and its sequence, the 39 columns that said kind, and every index and
 *    constraint whose name held the word, each to the same name with type in its place. Both words have
 *    four letters, so a name PostgreSQL cut at 63 characters is cut at the same place. It renames the
 *    columns whose names were the build's own: how often a key is expected to call, when a set-up code
 *    and a key stop working, when a key was last used, and where a dispute's event and a scheduled
 *    job's run stand, with the constraints named after them.
 * 3. It rewrites the stored values that held the old key: the fact of the two hooks not yet sent, and
 *    the block the queue keeps in a failed job's payload, by its fixed opening. Each is one statement
 *    that changes nothing where no row matches.
 * 4. It empties the kept answers of idempotent calls and Laravel's cache, which hold the old shape.
 *
 * The audit trail keeps every entry as it was written: a column's name is no row, and the fingerprints
 * hash the trail's columns under their old words whatever the columns are called.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var list<array{0: string, 1: string, 2: string}> The columns: table (new name), old column, new column. */
    private const array COLUMNS = [
        ['access_records', 'credential_kind', 'credential_type'],
        ['audit_entries', 'kind', 'type'],
        ['audit_entries', 'actor_kind', 'actor_type'],
        ['audit_entries', 'credential_kind', 'credential_type'],
        ['audit_entries', 'record_kind', 'record_type'],
        ['audit_sensitive_values', 'record_kind', 'record_type'],
        ['backup_runs', 'kind', 'type'],
        ['checkout_attempt_counts', 'source_kind', 'source_type'],
        ['checkout_guard_claims', 'claim_kind', 'claim_type'],
        ['coming_charge_announcements', 'kind', 'type'],
        ['contact_points', 'kind', 'type'],
        ['discount_codes', 'line_kind', 'line_type'],
        ['discount_redemptions', 'order_kind', 'order_type'],
        ['events', 'place_kind', 'place_type'],
        ['hardware', 'kind', 'type'],
        ['import_links', 'end_kind', 'end_type'],
        ['import_links', 'kind', 'type'],
        ['import_unplaced_records', 'kind', 'type'],
        ['imported_documents', 'kind', 'type'],
        ['invoice_adjustments', 'kind', 'type'],
        ['invoice_lines', 'kind', 'type'],
        ['invoices', 'kind', 'type'],
        ['line_type_tax_classes', 'line_kind', 'line_type'],
        ['mailing_lists', 'kind', 'type'],
        ['memberships', 'assignment_kind', 'assignment_type'],
        ['migration_steps', 'kind', 'type'],
        ['payment_methods', 'kind', 'type'],
        ['plugin_faults', 'kind', 'type'],
        ['process_master_keys', 'kind', 'type'],
        ['queue_item_notes', 'record_kind', 'record_type'],
        ['queue_item_takes', 'record_kind', 'record_type'],
        ['recovery_cases', 'kind', 'type'],
        ['role_grants', 'limit_kind', 'limit_type'],
        ['security_events', 'kind', 'type'],
        ['sign_in_address_checks', 'id_kind_seen', 'id_type_seen'],
        ['sign_in_links', 'kind', 'type'],
        ['sign_in_sessions', 'kind', 'type'],
        ['single_purpose_links', 'kind', 'type'],
        ['unmatched_payment_reports', 'kind', 'type'],
        ['integration_keys', 'expected_every_seconds', 'heartbeat_interval_seconds'],
        ['integration_keys', 'ends_at', 'expires_at'],
        ['phone_confirmation_codes', 'ends_at', 'expires_at'],
        ['hardware', 'set_up_ends_at', 'set_up_expires_at'],
        ['key_activity', 'last_called_at', 'last_used_at'],
        ['dispute_events', 'status', 'state'],
        ['scheduler_runs', 'status', 'state'],
    ];

    /** @var array<string, array<string, string>> The constraints, by the table's new name, old name to new. */
    private const array CONSTRAINTS = [
        'access_records' => ['access_records_kind_with_its_person' => 'access_records_type_with_its_person'],
        'backup_runs' => ['backup_runs_kind_known' => 'backup_runs_type_known'],
        'coming_charge_announcements' => ['coming_charge_announcements_kind_subject_id_renews_on_unique' => 'coming_charge_announcements_type_subject_id_renews_on_unique'],
        'contact_points' => ['contact_points_kind_known' => 'contact_points_type_known'],
        'discount_redemptions' => ['discount_redemptions_discount_code_id_order_kind_order_referenc' => 'discount_redemptions_discount_code_id_order_type_order_referenc'],
        'import_links' => [
            'import_links_kind_known' => 'import_links_type_known',
            'import_links_plugin_id_kind_source_reference_unique' => 'import_links_plugin_id_type_source_reference_unique',
        ],
        'imported_documents' => [
            'imported_documents_kind_known' => 'imported_documents_type_known',
            'imported_documents_plugin_id_kind_source_reference_unique' => 'imported_documents_plugin_id_type_source_reference_unique',
        ],
        'invoice_adjustments' => ['invoice_adjustments_kind_known' => 'invoice_adjustments_type_known'],
        'line_type_tax_classes' => [
            'line_kind_tax_classes_line_kind_unique' => 'line_type_tax_classes_line_type_unique',
            'line_kind_tax_classes_pkey' => 'line_type_tax_classes_pkey',
            'line_kind_tax_classes_public_id_unique' => 'line_type_tax_classes_public_id_unique',
            'line_kind_tax_classes_tax_class_id_foreign' => 'line_type_tax_classes_tax_class_id_foreign',
        ],
        'mailing_lists' => [
            'mailing_lists_kind_known' => 'mailing_lists_type_known',
            'mailing_lists_set_of_its_kind' => 'mailing_lists_set_of_its_type',
        ],
        'memberships' => ['memberships_assignment_kind_known' => 'memberships_assignment_type_known'],
        'migration_steps' => ['migration_steps_migration_kind_position_unique' => 'migration_steps_migration_type_position_unique'],
        'queue_item_takes' => ['queue_item_takes_queue_key_record_kind_record_reference_unique' => 'queue_item_takes_queue_key_record_type_record_reference_unique'],
        'dispute_events' => [
            'dispute_events_status' => 'dispute_events_state',
            'dispute_events_dispute_id_status_happened_at_unique' => 'dispute_events_dispute_id_state_happened_at_unique',
        ],
        'scheduler_runs' => ['scheduler_runs_status_known' => 'scheduler_runs_state_known'],
    ];

    /** @var array<string, string> The indexes that are no constraint's, old name to new. */
    private const array INDEXES = [
        'audit_entries_record_kind_record_public_id_sequence_index' => 'audit_entries_record_type_record_public_id_sequence_index',
        'audit_sensitive_values_record_kind_record_public_id_index' => 'audit_sensitive_values_record_type_record_public_id_index',
        'backup_runs_kind_contents_outcome_finished_at_index' => 'backup_runs_type_contents_outcome_finished_at_index',
        'contact_points_one_for_messages_per_kind' => 'contact_points_one_for_messages_per_type',
        'discount_redemptions_order_kind_order_reference_index' => 'discount_redemptions_order_type_order_reference_index',
        'invoice_lines_kind_for_record_index' => 'invoice_lines_type_for_record_index',
        'line_kind_tax_classes_tax_class_id_index' => 'line_type_tax_classes_tax_class_id_index',
        'queue_item_notes_queue_key_record_kind_record_reference_index' => 'queue_item_notes_queue_key_record_type_record_reference_index',
        'recovery_cases_kind_for_record_index' => 'recovery_cases_type_for_record_index',
        'security_events_kind_window_ends_at_index' => 'security_events_type_window_ends_at_index',
        'sign_in_links_person_id_kind_index' => 'sign_in_links_person_id_type_index',
        'sign_in_sessions_person_id_kind_index' => 'sign_in_sessions_person_id_type_index',
        'single_purpose_links_kind_subject_index' => 'single_purpose_links_type_subject_index',
    ];

    /** @var list<string> The hooks whose facts held the key `kind`. */
    private const array HOOKS = ['integrationKey.created', 'recoveryCase.opened'];

    /**
     * Refuse while a job waits, then rename, rewrite the values and empty what holds the old shape.
     *
     * @throws RuntimeException While the job queue holds a job.
     */
    public function up(): void
    {
        $waiting = (int) DB::scalar('SELECT count(*) FROM jobs');
        if ($waiting > 0) {
            throw new RuntimeException("The job queue holds {$waiting} job(s) under the old names, which no code after this migration can work. Let the workers empty the queue on the code before it, then upgrade again.");
        }

        DB::statement('ALTER TABLE line_kind_tax_classes RENAME TO line_type_tax_classes');
        DB::statement('ALTER SEQUENCE line_kind_tax_classes_id_seq RENAME TO line_type_tax_classes_id_seq');
        foreach (self::COLUMNS as [$table, $old, $new]) {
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

        foreach (self::HOOKS as $hook) {
            DB::update("UPDATE hook_outbox SET facts = (facts - 'kind') || jsonb_build_object('type', facts->'kind') WHERE name = ? AND facts->'kind' IS NOT NULL", [$hook]);
        }
        DB::update(<<<'SQL'
            UPDATE failed_jobs SET payload = regexp_replace(payload, '("mhJob":\{"id":("[^"]*"|null)),"kind":', '\1,"type":')
            WHERE payload ~ '"mhJob":\{"id":("[^"]*"|null),"kind":'
            SQL);

        DB::statement('DELETE FROM idempotency_keys');
        DB::statement('DELETE FROM cache');
    }
};
