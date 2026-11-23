<?php

/*
 * An automatic channel becomes a directory sync, and the member directory becomes the website directory,
 * by name alone (docs/design.md SLK-4, DIR-1 to DIR-4). Every table, column, index, constraint and sequence
 * whose name says so takes the new name: the tables `automatic_channels`, `automatic_channel_additions`,
 * `automatic_channel_refusals`, `channel_sync_marks` and `directory_listings`, the column
 * `automatic_channel_id` wherever it is, and the columns `in_directory` and `shown_in_directory`. They are
 * found in the database's own catalogue, so nothing named so is missed. A directory sync's columns `name` and
 * `private` become `channel_name` and `channel_private`, since they are its channel's. No row of a renamed
 * table is added, removed or changed.
 *
 * What holds an old name is deleted, and no row is rewritten: the answers kept for a repeat of an old
 * operation or that hold an old field, a job waiting or failed that names an old class, Laravel's cache; a
 * role's or a certification's permission apart that is one of the four old keys, and those keys in an
 * integration key's permissions; a notice's wordings, preferences and shared places under one of the three
 * old keys; the old job's schedules and runs; a reauthentication asked for an old operation, with its use
 * and the sign-in link that asked it; and the two old settings. The audit trail is not touched: its entries keep the names they were written with. Messages
 * already sent keep the key they were sent under.
 *
 * On the development machine this means a role, certification or key that held one of the four permissions
 * apart no longer holds it; a holder by level, by standing or by their own record holds what they held.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The names in the schema, old to new, longest first, so a name is renamed by its whole old part. */
    private const array SCHEMA = [
        'automatic_channel_refusals' => 'directory_sync_refusals',
        'automatic_channel_additions' => 'directory_sync_additions',
        'shown_in_directory' => 'shown_in_website_directory',
        'automatic_channel_id' => 'directory_sync_id',
        'directory_listings' => 'website_directory_listings',
        'automatic_channels' => 'directory_syncs',
        'channel_sync_marks' => 'directory_sync_marks',
        'in_directory' => 'in_website_directory',
    ];

    /** The four permission keys that are gone. */
    private const array PERMISSIONS = ['messages.channel.view', 'messages.channel.manage', 'members.directory.own', 'members.directory.search'];

    /** The operations that are gone. */
    private const array OPERATIONS = [
        'listAutomaticChannels', 'createAutomaticChannel', 'readAutomaticChannel', 'deleteAutomaticChannel',
        'searchDirectory', 'readDirectoryEntry', 'readDirectoryPhoto', 'readDirectoryListing', 'changeDirectoryListing',
    ];

    /** The operations whose name stays but whose kept answer holds an old field: a profile field's inDirectory. */
    private const array KEPT_WITH_OLD_FIELDS = ['createProfileField'];

    /** What a job's payload holds that names an old class: a namespace the classes left. */
    private const array PAYLOAD_WORDS = ['Channels\\', '\\Directory\\'];

    /** The three notice keys that are gone. */
    private const array NOTICES = ['channels.removed', 'channels.notRemoved', 'channels.notAdded'];

    /** The scheduled job's key that is gone. */
    private const string JOB = 'channels.syncAutomaticChannels';

    /** The two settings that are gone. */
    private const array SETTINGS = ['automaticChannelRemovalsPerRun', 'directorySearchesPerMinute'];

    /**
     * Rename what the schema names so, and delete what holds an old name.
     */
    public function up(): void
    {
        $this->renameSchema();
        DB::statement('ALTER TABLE directory_syncs RENAME COLUMN name TO channel_name');
        DB::statement('ALTER TABLE directory_syncs RENAME COLUMN private TO channel_private');

        $in = static fn (array $values): string => implode(', ', array_fill(0, count($values), '?'));

        DB::delete('DELETE FROM role_permissions_apart WHERE permission IN ('.$in(self::PERMISSIONS).')', self::PERMISSIONS);
        DB::delete('DELETE FROM certification_permissions_apart WHERE permission IN ('.$in(self::PERMISSIONS).')', self::PERMISSIONS);
        foreach (self::PERMISSIONS as $permission) {
            DB::update('UPDATE integration_keys SET permissions = permissions - ?::text WHERE permissions @> jsonb_build_array(?::text)', [$permission, $permission]);
        }

        foreach (['notification_wordings', 'notification_preferences', 'notification_shared_places'] as $table) {
            DB::delete("DELETE FROM {$table} WHERE notification_key IN (".$in(self::NOTICES).')', self::NOTICES);
        }
        DB::delete('DELETE FROM scheduled_jobs WHERE job = ?', [self::JOB]);
        DB::delete('DELETE FROM scheduler_runs WHERE job = ?', [self::JOB]);
        $asked = 'SELECT id FROM reauthentications WHERE operation IN ('.$in(self::OPERATIONS).')';
        DB::delete("DELETE FROM reauthentication_uses WHERE reauthentication_id IN ({$asked})", self::OPERATIONS);
        DB::delete("DELETE FROM sign_in_links WHERE reauthentication_id IN ({$asked})", self::OPERATIONS);
        DB::delete('DELETE FROM reauthentications WHERE operation IN ('.$in(self::OPERATIONS).')', self::OPERATIONS);
        DB::delete('DELETE FROM settings WHERE name IN ('.$in(self::SETTINGS).')', self::SETTINGS);

        $kept = [...self::OPERATIONS, ...self::KEPT_WITH_OLD_FIELDS];
        DB::delete('DELETE FROM idempotency_keys WHERE operation_id IN ('.$in($kept).')', $kept);
        foreach (self::PAYLOAD_WORDS as $word) {
            DB::delete("DELETE FROM jobs WHERE payload LIKE ? ESCAPE '!'", ['%'.$word.'%']);
            DB::delete("DELETE FROM failed_jobs WHERE payload LIKE ? ESCAPE '!'", ['%'.$word.'%']);
        }
        DB::statement('DELETE FROM cache');
    }

    /**
     * Rename each table, then each column, constraint, index and sequence left, whose name holds an old
     * name. A constraint's index takes its constraint's new name.
     */
    private function renameSchema(): void
    {
        foreach (self::SCHEMA as $old => $new) {
            $like = '%'.$old.'%';
            $rename = static fn (string $name): string => (string) preg_replace('/(?<![a-z])'.preg_quote($old, '/').'/', $new, $name);

            foreach (DB::select('SELECT tablename FROM pg_tables WHERE schemaname = current_schema() AND tablename = ?', [$old]) as $row) {
                DB::statement("ALTER TABLE {$row->tablename} RENAME TO {$new}");
            }
            foreach (DB::select('SELECT table_name, column_name FROM information_schema.columns WHERE table_schema = current_schema() AND column_name = ? ORDER BY table_name', [$old]) as $row) {
                DB::statement("ALTER TABLE {$row->table_name} RENAME COLUMN {$row->column_name} TO {$new}");
            }
            foreach (DB::select('SELECT conrelid::regclass::text AS table_name, conname FROM pg_constraint WHERE connamespace = current_schema()::regnamespace AND conname LIKE ? ORDER BY conname', [$like]) as $row) {
                if ($rename($row->conname) !== $row->conname) {
                    DB::statement("ALTER TABLE {$row->table_name} RENAME CONSTRAINT {$row->conname} TO {$rename($row->conname)}");
                }
            }
            foreach (DB::select('SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() AND indexname LIKE ? ORDER BY indexname', [$like]) as $row) {
                if ($rename($row->indexname) !== $row->indexname) {
                    DB::statement("ALTER INDEX {$row->indexname} RENAME TO {$rename($row->indexname)}");
                }
            }
            foreach (DB::select("SELECT relname FROM pg_class WHERE relkind = 'S' AND relnamespace = current_schema()::regnamespace AND relname LIKE ? ORDER BY relname", [$like]) as $row) {
                if ($rename($row->relname) !== $row->relname) {
                    DB::statement("ALTER SEQUENCE {$row->relname} RENAME TO {$rename($row->relname)}");
                }
            }
        }
    }
};
