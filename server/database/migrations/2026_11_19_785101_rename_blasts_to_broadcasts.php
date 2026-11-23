<?php

/*
 * A blast becomes a broadcast, by name alone (docs/design.md MSG-4, OPS-11): one message a person writes and
 * sends to mailing lists is called by the usual word. Every table, column, index, constraint and sequence
 * whose name says blast says broadcast: today the tables `blasts`, `blast_lists`, `blast_shared_places` and
 * `blast_recipients`, the column `blast_id` of the last three and of `messages`, `list_unsubscribes` and
 * `announcements`, and each index, constraint and sequence of them. They are found in the database's own
 * catalogue, so nothing named so is missed. No row of a renamed table is added or removed, and no value
 * of one changes.
 *
 * Every name a row holds of the part is rewritten: the three permission keys messages.blast.view, .write
 * and .send, where a role or a certification carries one apart and where an integration key was given
 * one; the key of the scheduled job that sends what is due, where an admin scheduled it and where a run
 * of it is recorded; and the report blastResults with its column blast, where a view, a schedule, a run
 * or an export names them. Audit entries keep the names they were written with, and the rename writes one
 * entry of its own, as the system's doing, that names each old name with its new one.
 *
 * The answers kept for a repeat that name the part, a job waiting or failed that names one of its
 * classes, and Laravel's cache, all of which hold the old names, are removed. It names the old names as
 * plain strings. Run again, it finds nothing left to rename and writes no second entry.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Contracts\Permissions\HoldingsCache;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Audit\AuditPath;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:blastsToBroadcasts';

    /** The old word, as the database's names hold it. */
    private const string OLD = 'blast';

    /** The new word. */
    private const string NEW = 'broadcast';

    /** The records' types, old to new. */
    private const array RECORD_TYPES = [
        'blast' => 'broadcast',
        'blastList' => 'broadcastList',
        'blastSharedPlace' => 'broadcastSharedPlace',
    ];

    /** The permission keys, old to new. */
    private const array PERMISSIONS = [
        'messages.blast.view' => 'messages.broadcast.view',
        'messages.blast.write' => 'messages.broadcast.write',
        'messages.blast.send' => 'messages.broadcast.send',
    ];

    /** The operations, old to new. */
    private const array OPERATIONS = [
        'listBlasts' => 'listBroadcasts',
        'createBlast' => 'createBroadcast',
        'readBlast' => 'readBroadcast',
        'changeBlast' => 'changeBroadcast',
        'removeBlast' => 'removeBroadcast',
        'previewBlast' => 'previewBroadcast',
        'sendBlast' => 'sendBroadcast',
        'cancelBlastSend' => 'cancelBroadcastSend',
        'sendBlastTest' => 'sendBroadcastTest',
    ];

    /** The scheduled job's key, old to new. */
    private const array JOBS = ['blasts.sendDue' => 'broadcasts.sendDue'];

    /** The report's key, old to new. */
    private const array REPORTS = ['blastResults' => 'broadcastResults'];

    /** The tables that keep a report's key. */
    private const array REPORT_TABLES = ['saved_views', 'report_schedules', 'report_runs', 'exports'];

    /** The tables that keep a report's grouping and sort by a column's key. */
    private const array COLUMN_TABLES = ['saved_views', 'report_schedules', 'report_runs'];

    /**
     * Rename what the schema names so, rewrite the names held in rows, remove what keeps the old names,
     * and write the rename's entry.
     */
    public function up(): void
    {
        $this->renameSchema();

        foreach (self::PERMISSIONS as $old => $new) {
            // A record that carries both keeps the new one alone, so the rename never breaks a record's carrying each once.
            DB::delete('DELETE FROM role_permissions_apart old WHERE old.permission = ? AND EXISTS (SELECT 1 FROM role_permissions_apart kept WHERE kept.role_id = old.role_id AND kept.permission = ?)', [$old, $new]);
            DB::update('UPDATE role_permissions_apart SET permission = ? WHERE permission = ?', [$new, $old]);
            DB::delete('DELETE FROM certification_permissions_apart old WHERE old.permission = ? AND EXISTS (SELECT 1 FROM certification_permissions_apart kept WHERE kept.certification_id = old.certification_id AND kept.permission = ?)', [$old, $new]);
            DB::update('UPDATE certification_permissions_apart SET permission = ? WHERE permission = ?', [$new, $old]);
            DB::update('UPDATE integration_keys SET permissions = replace(permissions::text, ?, ?)::jsonb WHERE permissions::text LIKE ?', ['"'.$old.'"', '"'.$new.'"', '%"'.$old.'"%']);
        }
        foreach (self::JOBS as $old => $new) {
            DB::update('UPDATE scheduled_jobs SET job = ? WHERE job = ?', [$new, $old]);
            DB::update('UPDATE scheduler_runs SET job = ? WHERE job = ?', [$new, $old]);
        }
        foreach (self::REPORTS as $old => $new) {
            foreach (self::REPORT_TABLES as $table) {
                DB::update("UPDATE {$table} SET report_key = ? WHERE report_key = ?", [$new, $old]);
            }
            foreach (self::COLUMN_TABLES as $table) {
                DB::update("UPDATE {$table} SET group_by = ? WHERE group_by = ? AND report_key = ?", [self::NEW, self::OLD, $new]);
                DB::update("UPDATE {$table} SET sort = replace(sort, ?, ?) WHERE sort LIKE ? AND report_key = ?", [self::OLD, self::NEW, '%'.self::OLD.'%', $new]);
            }
            DB::update('UPDATE report_runs SET result = replace(result::text, ?, ?)::jsonb WHERE report_key = ? AND result::text LIKE ?', ['"'.self::OLD.'"', '"'.self::NEW.'"', $new, '%"'.self::OLD.'"%']);
        }

        DB::delete('DELETE FROM idempotency_keys WHERE operation_id ILIKE ? OR body ILIKE ?', ['%'.self::OLD.'%', '%'.self::OLD.'%']);
        DB::delete('DELETE FROM jobs WHERE payload ILIKE ?', ['%'.self::OLD.'%']);
        DB::delete('DELETE FROM failed_jobs WHERE payload ILIKE ?', ['%'.self::OLD.'%']);
        DB::statement('DELETE FROM cache');

        $renamed = [];
        foreach (['recordType' => self::RECORD_TYPES, 'permission' => self::PERMISSIONS, 'operation' => self::OPERATIONS, 'scheduledJob' => self::JOBS, 'report' => self::REPORTS] as $what => $names) {
            foreach ($names as $old => $new) {
                $renamed["{$what}.{$old}"] = [$old, $new];
            }
        }
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static fn (): bool => app(AuditPath::class)->recordRename(pathinfo(__FILE__, PATHINFO_FILENAME), $renamed));
        app(HoldingsCache::class)->forget();
    }

    /**
     * Rename each table, then each column, constraint, index and sequence left, whose name says blast. A
     * constraint's index takes its constraint's new name.
     */
    private function renameSchema(): void
    {
        $like = '%'.self::OLD.'%';
        $rename = static fn (string $name): string => str_replace(self::OLD, self::NEW, $name);

        foreach (DB::select('SELECT tablename FROM pg_tables WHERE schemaname = current_schema() AND tablename LIKE ? ORDER BY tablename', [$like]) as $row) {
            DB::statement("ALTER TABLE {$row->tablename} RENAME TO {$rename($row->tablename)}");
        }
        foreach (DB::select('SELECT table_name, column_name FROM information_schema.columns WHERE table_schema = current_schema() AND column_name LIKE ? ORDER BY table_name, column_name', [$like]) as $row) {
            DB::statement("ALTER TABLE {$row->table_name} RENAME COLUMN {$row->column_name} TO {$rename($row->column_name)}");
        }
        foreach (DB::select('SELECT conrelid::regclass::text AS table_name, conname FROM pg_constraint WHERE connamespace = current_schema()::regnamespace AND conname LIKE ? ORDER BY conname', [$like]) as $row) {
            DB::statement("ALTER TABLE {$row->table_name} RENAME CONSTRAINT {$row->conname} TO {$rename($row->conname)}");
        }
        foreach (DB::select('SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() AND indexname LIKE ? ORDER BY indexname', [$like]) as $row) {
            DB::statement("ALTER INDEX {$row->indexname} RENAME TO {$rename($row->indexname)}");
        }
        foreach (DB::select("SELECT relname FROM pg_class WHERE relkind = 'S' AND relnamespace = current_schema()::regnamespace AND relname LIKE ? ORDER BY relname", [$like]) as $row) {
            DB::statement("ALTER SEQUENCE {$row->relname} RENAME TO {$rename($row->relname)}");
        }
    }
};
