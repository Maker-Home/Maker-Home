<?php

/*
 * The orientation photo becomes the private photo, by name alone (docs/design.md MEM-13, MEM-18, OPS-11):
 * the picture the organization takes of a person in person, which a course's instructors may now set for
 * their students as well as a role. `person_orientation_photos` becomes `person_private_photos`, with each
 * index, constraint and sequence of it whose name says orientation_photo; every name a row holds of it is
 * rewritten: the permission key members.orientationPhoto.set to members.privatePhoto.set where a role or a
 * certification carries it apart and where an integration key was given it (a personal token holds it
 * through its person, by no name of its own), and the purpose of the stored files of the photos. No row of
 * the table is added or removed, and no value of one changes. Audit entries keep the names they were
 * written with, and the rename writes one entry of its own, as the system's doing, that names each old
 * name with its new one: the table, the record's type, the permission key and the operations.
 *
 * The answers kept for a repeat of the one operation that keeps an answer holding a person whole,
 * createPerson, held the field by its old name, and are forgotten; Laravel's cache, which holds the old
 * names, is emptied. It names the old names as plain strings. Run again, it finds nothing left to rename
 * and writes no second entry.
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
    private const string CAUSE = 'migration:orientationPhotoToPrivatePhoto';

    /** The migration's name, which its entry is filed under. */
    private const string NAME = '2026_11_19_711101_rename_the_orientation_photo_to_the_private_photo';

    /** The table, old name to new. */
    private const array TABLES = ['person_orientation_photos' => 'person_private_photos'];

    /** The record's type, old to new. */
    private const array RECORD_TYPES = ['personOrientationPhoto' => 'personPrivatePhoto'];

    /** The permission key, old to new. */
    private const array PERMISSIONS = ['members.orientationPhoto.set' => 'members.privatePhoto.set'];

    /** The purpose of the stored files, old to new. */
    private const array PURPOSES = ['personOrientationPhoto' => 'personPrivatePhoto'];

    /** The operations, old to new. */
    private const array OPERATIONS = [
        'readPersonOrientationPhoto' => 'readPersonPrivatePhoto',
        'setPersonOrientationPhoto' => 'setPersonPrivatePhoto',
    ];

    /** The operations whose kept answers hold a person whole. */
    private const array KEPT_ANSWERS = ['createPerson'];

    /**
     * Rename the table and what it holds, rewrite the names held in rows, and write the rename's entry.
     */
    public function up(): void
    {
        foreach (self::TABLES as $old => $new) {
            if (DB::scalar('SELECT to_regclass(?)', [$old]) !== null && DB::scalar('SELECT to_regclass(?)', [$new]) === null) {
                DB::statement("ALTER TABLE {$old} RENAME TO {$new}");
            }
            DB::statement("ALTER SEQUENCE IF EXISTS {$old}_id_seq RENAME TO {$new}_id_seq");
        }
        $this->renameIndexesAndConstraints(array_values(self::TABLES));

        foreach (self::PERMISSIONS as $old => $new) {
            // A record that carries both keeps the new one alone, so the rename never breaks a record's carrying each once.
            DB::delete('DELETE FROM role_permissions_apart old WHERE old.permission = ? AND EXISTS (SELECT 1 FROM role_permissions_apart kept WHERE kept.role_id = old.role_id AND kept.permission = ?)', [$old, $new]);
            DB::update('UPDATE role_permissions_apart SET permission = ? WHERE permission = ?', [$new, $old]);
            DB::delete('DELETE FROM certification_permissions_apart old WHERE old.permission = ? AND EXISTS (SELECT 1 FROM certification_permissions_apart kept WHERE kept.certification_id = old.certification_id AND kept.permission = ?)', [$old, $new]);
            DB::update('UPDATE certification_permissions_apart SET permission = ? WHERE permission = ?', [$new, $old]);
            DB::update('UPDATE integration_keys SET permissions = replace(permissions::text, ?, ?)::jsonb WHERE permissions::text LIKE ?', ['"'.$old.'"', '"'.$new.'"', '%"'.$old.'"%']);
        }
        foreach (self::PURPOSES as $old => $new) {
            DB::update('UPDATE stored_files SET purpose = ? WHERE purpose = ?', [$new, $old]);
        }
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
        DB::statement('DELETE FROM cache');

        $renamed = [];
        foreach (['table' => self::TABLES, 'recordType' => self::RECORD_TYPES, 'permission' => self::PERMISSIONS, 'filePurpose' => self::PURPOSES, 'operation' => self::OPERATIONS] as $what => $names) {
            foreach ($names as $old => $new) {
                $renamed["{$what}.{$old}"] = [$old, $new];
            }
        }
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static fn (): bool => app(AuditPath::class)->recordRename(self::NAME, $renamed));
        app(HoldingsCache::class)->forget();
    }

    /**
     * Rename each constraint, then each index left, of the tables named, whose name says orientation_photo.
     *
     * @param  list<string>  $tables  The tables, by their new names.
     */
    private function renameIndexesAndConstraints(array $tables): void
    {
        $list = implode(', ', array_map(static fn (string $table): string => "'{$table}'", $tables));
        $rename = static fn (string $name): string => str_replace('orientation_photo', 'private_photo', $name);

        foreach (DB::select("SELECT conrelid::regclass::text AS table_name, conname FROM pg_constraint WHERE conrelid::regclass::text IN ({$list}) AND conname LIKE '%orientation_photo%'") as $row) {
            $new = $rename($row->conname);
            DB::statement("ALTER TABLE {$row->table_name} RENAME CONSTRAINT {$row->conname} TO {$new}");
        }
        foreach (DB::select("SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() AND tablename IN ({$list}) AND indexname LIKE '%orientation_photo%'") as $row) {
            $new = $rename($row->indexname);
            DB::statement("ALTER INDEX {$row->indexname} RENAME TO {$new}");
        }
    }
};
