<?php

/*
 * Proving again who you are is reauthentication, the name widely used systems give it
 * (`docs/reference/glossary.md`). This renames the database's own names and the stored values that held the build's old
 * phrase for it, so the code that reads them by their new names finds them. It names the old names as
 * plain strings and uses no class of the code.
 *
 * In order, all in the one transaction of the upgrade:
 *
 * 1. It refuses while the job queue holds any job: a waiting job names classes and keys the code no
 *    longer has. The workers empty the queue on the code before it. A fresh install has none.
 * 2. It renames the two tables, their sequence, the two columns that point at the first, and every index
 *    and constraint whose name held the old words.
 * 3. It rewrites the stored values that held the old names, each with one statement that changes nothing
 *    where no row matches: the four settings by their names, the two notification keys wherever a key is
 *    kept, the two types of an emailed link, and a client's registered return address whose path is the
 *    frontend's old return path on the host of the address, so a frontend registered before comes back to
 *    its new path with no step by hand.
 * 4. It empties the kept answers of idempotent calls and Laravel's cache, which hold the old shape.
 *
 * The audit trail keeps every entry as it was written: an entry names the table and the record as they
 * were called then, and its fingerprint covers what it holds, which is not changed.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var array<string, string> The tables, old name to new. */
    private const array TABLES = ['fresh_proofs' => 'reauthentications', 'fresh_proof_uses' => 'reauthentication_uses'];

    /** @var list<array{0: string, 1: string, 2: string}> The columns: table (new name), old column, new column. */
    private const array COLUMNS = [
        ['reauthentication_uses', 'fresh_proof_id', 'reauthentication_id'],
        ['sign_in_links', 'fresh_proof_id', 'reauthentication_id'],
    ];

    /** @var array<string, array<string, string>> The constraints, by the table's new name, old name to new. */
    private const array CONSTRAINTS = [
        'reauthentications' => [
            'fresh_proofs_pkey' => 'reauthentications_pkey',
            'fresh_proofs_public_id_unique' => 'reauthentications_public_id_unique',
            'fresh_proofs_sign_in_session_id_foreign' => 'reauthentications_sign_in_session_id_foreign',
        ],
        'reauthentication_uses' => [
            'fresh_proof_uses_pkey' => 'reauthentication_uses_pkey',
            'fresh_proof_uses_fresh_proof_id_foreign' => 'reauthentication_uses_reauthentication_id_foreign',
        ],
        'sign_in_links' => ['sign_in_links_fresh_proof_id_foreign' => 'sign_in_links_reauthentication_id_foreign'],
    ];

    /** @var array<string, string> The indexes that are no constraint's, old name to new. */
    private const array INDEXES = ['fresh_proofs_sign_in_session_id_given_at_index' => 'reauthentications_sign_in_session_id_given_at_index'];

    /** @var array<string, string> The settings, old name to new. */
    private const array SETTINGS = [
        'freshProofSeconds' => 'reauthenticationSeconds',
        'freshProofRequestSeconds' => 'reauthenticationRequestSeconds',
        'freshProofLinkSeconds' => 'reauthenticationLinkSeconds',
        'oneCallProofSeconds' => 'oneCallReauthenticationSeconds',
    ];

    /** @var array<string, string> The notification keys, old to new. */
    private const array NOTIFICATIONS = [
        'signIn.freshProofLink' => 'signIn.reauthenticationLink',
        'signIn.securityProofLink' => 'signIn.securityReauthenticationLink',
    ];

    /** @var list<string> The tables that keep a notification's key, in `notification_key`. */
    private const array NOTIFICATION_TABLES = ['messages', 'notification_wordings', 'notification_shared_places', 'notification_preferences'];

    /** @var array<string, string> The types of an emailed link, old to new. */
    private const array LINK_TYPES = ['freshProof' => 'reauthentication', 'securityProof' => 'securityReauthentication'];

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

        foreach (self::TABLES as $old => $new) {
            DB::statement("ALTER TABLE {$old} RENAME TO {$new}");
        }
        DB::statement('ALTER SEQUENCE fresh_proofs_id_seq RENAME TO reauthentications_id_seq');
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

        foreach (self::SETTINGS as $old => $new) {
            DB::update('UPDATE settings SET name = ? WHERE name = ?', [$new, $old]);
        }
        foreach (self::NOTIFICATION_TABLES as $table) {
            foreach (self::NOTIFICATIONS as $old => $new) {
                DB::update("UPDATE {$table} SET notification_key = ? WHERE notification_key = ?", [$new, $old]);
            }
        }
        foreach (self::LINK_TYPES as $old => $new) {
            DB::update('UPDATE sign_in_links SET type = ? WHERE type = ?', [$new, $old]);
        }
        // The addresses are a JSON list, with its slashes written plain or escaped.
        DB::update(<<<'SQL'
            UPDATE oauth_clients SET redirect_uris = regexp_replace(redirect_uris, '("https?:(\\?/){2}[^/"\\]+)(\\?/)freshProof(\\?/)return"', '\1\3reauthentication\4return"', 'g')
            WHERE redirect_uris ~ '"https?:(\\?/){2}[^/"\\]+(\\?/)freshProof(\\?/)return"'
            SQL);

        DB::statement('DELETE FROM idempotency_keys');
        DB::statement('DELETE FROM cache');
    }
};
