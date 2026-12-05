<?php

/*
 * A proof for a lower price becomes an affiliation, by name alone (docs/design.md MEM-23, PAY-17). Every
 * table, column, index, constraint and sequence that says proof says affiliation: `proof_types` to
 * `affiliation_types`, `proofs` to `affiliations`, `proof_expiry_announcements` to
 * `affiliation_expiry_announcements`, the column `proof_type_id` of `affiliations` and of `discount_codes`
 * to `affiliation_type_id`, and the column `proof_id` of the working table to `affiliation_id`.
 *
 * The names rows hold that the catalogues no longer know are rewritten, since nothing would read them
 * otherwise: the permission keys a role, a certification or an integration key holds, so each keeps what
 * it was given; the notice's key on its messages, its wordings, the choices and shared places made for it
 * and the notices an import brought, so each is still the notice's; and the setting of the days ahead the
 * notice is told, so a value an admin set is still read. No row is added or removed. Audit entries keep
 * the names they were written with. It names the old names as plain strings and uses no class of the code.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The tables, old name to new. */
    private const array TABLES = [
        'proof_types' => 'affiliation_types',
        'proofs' => 'affiliations',
        'proof_expiry_announcements' => 'affiliation_expiry_announcements',
    ];

    /** The columns, by their table's new name: old name to new. */
    private const array COLUMNS = [
        'affiliations' => ['proof_type_id' => 'affiliation_type_id'],
        'discount_codes' => ['proof_type_id' => 'affiliation_type_id'],
        'affiliation_expiry_announcements' => ['proof_id' => 'affiliation_id'],
    ];

    /** The permission keys, old to new. */
    private const array PERMISSIONS = [
        'members.proof.view' => 'members.affiliation.view',
        'members.proof.create' => 'members.affiliation.create',
        'members.proof.end' => 'members.affiliation.end',
        'members.proofType.view' => 'members.affiliationType.view',
        'members.proofType.create' => 'members.affiliationType.create',
        'members.proofType.edit' => 'members.affiliationType.edit',
        'members.proofType.delete' => 'members.affiliationType.delete',
    ];

    /** The tables that keep a notice's key. */
    private const array NOTICE_TABLES = ['messages', 'notification_wordings', 'notification_preferences', 'notification_shared_places', 'imported_member_notices'];

    /**
     * Rename the tables and what they hold, then rewrite the names held in rows.
     */
    public function up(): void
    {
        foreach (self::TABLES as $old => $new) {
            DB::statement("ALTER TABLE {$old} RENAME TO {$new}");
        }
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $old => $new) {
                DB::statement("ALTER TABLE {$table} RENAME COLUMN {$old} TO {$new}");
            }
        }
        $this->renameIndexesAndConstraints([...array_values(self::TABLES), 'discount_codes']);

        foreach (self::PERMISSIONS as $old => $new) {
            DB::update('UPDATE role_permissions SET permission = ? WHERE permission = ?', [$new, $old]);
            DB::update('UPDATE certification_permissions SET permission = ? WHERE permission = ?', [$new, $old]);
        }
        // An integration key holds its permissions as a list of keys.
        DB::statement(<<<'SQL'
            UPDATE integration_keys SET permissions = (
                SELECT jsonb_agg(to_jsonb(regexp_replace(regexp_replace(name, '^members\.proofType\.', 'members.affiliationType.'), '^members\.proof\.', 'members.affiliation.')) ORDER BY position)
                FROM jsonb_array_elements_text(permissions) WITH ORDINALITY AS held(name, position))
            WHERE jsonb_typeof(permissions) = 'array' AND permissions::text LIKE '%"members.proof%'
            SQL);
        foreach (self::NOTICE_TABLES as $table) {
            DB::update("UPDATE {$table} SET notification_key = 'affiliation.expiring' WHERE notification_key = 'proof.expiring'");
        }
        DB::update("UPDATE settings SET name = 'affiliationExpiringNoticeDays' WHERE name = 'proofExpiringNoticeDays'");
    }

    /**
     * Rename each constraint, then each index and sequence left, of the tables named, whose name says proof.
     *
     * @param  list<string>  $tables  The tables, by their new names.
     */
    private function renameIndexesAndConstraints(array $tables): void
    {
        $list = implode(', ', array_map(static fn (string $table): string => "'{$table}'", $tables));
        $rename = static fn (string $name): string => str_replace('proof', 'affiliation', $name);

        foreach (DB::select("SELECT conrelid::regclass::text AS table_name, conname FROM pg_constraint WHERE conrelid::regclass::text IN ({$list}) AND conname LIKE '%proof%'") as $row) {
            DB::statement("ALTER TABLE {$row->table_name} RENAME CONSTRAINT {$row->conname} TO {$rename($row->conname)}");
        }
        foreach (DB::select("SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() AND tablename IN ({$list}) AND indexname LIKE '%proof%'") as $row) {
            DB::statement("ALTER INDEX {$row->indexname} RENAME TO {$rename($row->indexname)}");
        }
        foreach (DB::select("SELECT sequencename FROM pg_sequences WHERE schemaname = current_schema() AND sequencename LIKE 'proof%'") as $row) {
            DB::statement("ALTER SEQUENCE {$row->sequencename} RENAME TO {$rename($row->sequencename)}");
        }
    }
};
