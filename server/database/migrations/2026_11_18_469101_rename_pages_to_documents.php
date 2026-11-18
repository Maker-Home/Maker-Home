<?php

/*
 * A page becomes a document, by name alone (docs/design.md CNT-7, OPS-11). Pages and agreements are to be
 * one record, and this is its first step: every table, column, index, constraint and sequence of the
 * pages that says page says document, and every name a row holds of the part's catalogue entries is
 * rewritten to the new name: the three permission keys, where a role holds one apart and where an
 * integration key was given one, and the purpose of the stored files of documents. No row of a renamed
 * table is added or removed, and no value of one changes. Audit entries keep the names they were written
 * with, and the rename writes one entry of its own, as the system's doing, that names each old name with
 * its new one: the tables, the records' types, the permission keys and the operations.
 *
 * The tables: `pages` to `documents`, `page_versions` to `document_versions`, `page_files` to
 * `document_files` and `page_version_files` to `document_version_files`. The columns: `page_id` (of the
 * versions and the files) to `document_id`, and of the files of a version `page_version_id` to
 * `document_version_id` and `page_file` to `document_file`. Each index, constraint and sequence of those
 * tables whose name says page says document.
 *
 * It refuses while the job queue holds any job, since a waiting job names classes the code no longer
 * has: the workers empty the queue on the code before it, and a fresh install has none. It removes the
 * kept answers of `createPage`, the one operation of the part that keeps them, and empties Laravel's
 * cache, which holds the old names. It names the old names as plain strings. Run again, it finds nothing
 * left to rename and writes no second entry.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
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
    private const string CAUSE = 'migration:pagesToDocuments';

    /** The migration's name, which its entry is filed under. */
    private const string NAME = '2026_11_18_469101_rename_pages_to_documents';

    /** The tables, old name to new. */
    private const array TABLES = [
        'pages' => 'documents',
        'page_versions' => 'document_versions',
        'page_files' => 'document_files',
        'page_version_files' => 'document_version_files',
    ];

    /** The columns, by their table's new name: old name to new. */
    private const array COLUMNS = [
        'document_versions' => ['page_id' => 'document_id'],
        'document_files' => ['page_id' => 'document_id'],
        'document_version_files' => ['page_version_id' => 'document_version_id', 'page_file' => 'document_file'],
    ];

    /** The records' types, old to new. */
    private const array RECORD_TYPES = [
        'page' => 'document',
        'pageVersion' => 'documentVersion',
        'pageFile' => 'documentFile',
        'pageVersionFile' => 'documentVersionFile',
    ];

    /** The permission keys, old to new. */
    private const array PERMISSIONS = [
        'messages.page.read' => 'messages.document.read',
        'messages.page.viewAll' => 'messages.document.viewAll',
        'messages.page.manage' => 'messages.document.manage',
    ];

    /** The operations, old to new. */
    private const array OPERATIONS = [
        'listPages' => 'listDocuments',
        'listPublicPages' => 'listPublicDocuments',
        'listManagedPages' => 'listManagedDocuments',
        'readPage' => 'readDocument',
        'readPublicPage' => 'readPublicDocument',
        'readManagedPage' => 'readManagedDocument',
        'readPageFile' => 'readDocumentFile',
        'readPublicPageFile' => 'readPublicDocumentFile',
        'readManagedPageFile' => 'readManagedDocumentFile',
        'listPageVersions' => 'listDocumentVersions',
        'readPageVersion' => 'readDocumentVersion',
        'createPage' => 'createDocument',
        'changePage' => 'changeDocument',
        'retirePage' => 'retireDocument',
        'addPageFile' => 'addDocumentFile',
        'removePageFile' => 'removeDocumentFile',
    ];

    /** The operations whose answers were kept for a repeat. */
    private const array KEPT_ANSWERS = ['createPage'];

    /**
     * Refuse while a job waits, rename the tables and what they hold, rewrite the names held in rows, and
     * write the rename's entry.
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
            if (DB::scalar('SELECT to_regclass(?)', [$old]) !== null) {
                DB::statement("ALTER TABLE {$old} RENAME TO {$new}");
            }
        }
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $old => $new) {
                if (DB::table('information_schema.columns')->where('table_schema', DB::raw('current_schema()'))->where('table_name', $table)->where('column_name', $old)->exists()) {
                    DB::statement("ALTER TABLE {$table} RENAME COLUMN {$old} TO {$new}");
                }
            }
        }
        $this->renameIndexesAndConstraints(array_values(self::TABLES));
        foreach (self::TABLES as $old => $new) {
            DB::statement("ALTER SEQUENCE IF EXISTS {$old}_id_seq RENAME TO {$new}_id_seq");
        }

        foreach (self::PERMISSIONS as $old => $new) {
            DB::update('UPDATE role_permissions_apart SET permission = ? WHERE permission = ?', [$new, $old]);
            DB::update('UPDATE integration_keys SET permissions = replace(permissions::text, ?, ?)::jsonb WHERE permissions::text LIKE ?', ['"'.$old.'"', '"'.$new.'"', '%"'.$old.'"%']);
        }
        DB::update("UPDATE stored_files SET purpose = 'documentFile' WHERE purpose = 'pageFile'");
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
        DB::statement('DELETE FROM cache');

        $renamed = [];
        foreach (['table' => self::TABLES, 'recordType' => self::RECORD_TYPES, 'permission' => self::PERMISSIONS, 'operation' => self::OPERATIONS] as $what => $names) {
            foreach ($names as $old => $new) {
                $renamed["{$what}.{$old}"] = [$old, $new];
            }
        }
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static fn (): bool => app(AuditPath::class)->recordRename(self::NAME, $renamed));
    }

    /**
     * Rename each constraint, then each index left, of the tables named, whose name says page: page to
     * document. A constraint's index takes its constraint's new name.
     *
     * @param  list<string>  $tables  The tables, by their new names.
     */
    private function renameIndexesAndConstraints(array $tables): void
    {
        $list = implode(', ', array_map(static fn (string $table): string => "'{$table}'", $tables));
        $rename = static fn (string $name): string => str_replace('page', 'document', $name);

        foreach (DB::select("SELECT conrelid::regclass::text AS table_name, conname FROM pg_constraint WHERE conrelid::regclass::text IN ({$list}) AND conname LIKE '%page%'") as $row) {
            $new = $rename($row->conname);
            DB::statement("ALTER TABLE {$row->table_name} RENAME CONSTRAINT {$row->conname} TO {$new}");
        }
        foreach (DB::select("SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() AND tablename IN ({$list}) AND indexname LIKE '%page%'") as $row) {
            $new = $rename($row->indexname);
            DB::statement("ALTER INDEX {$row->indexname} RENAME TO {$new}");
        }
    }
};
