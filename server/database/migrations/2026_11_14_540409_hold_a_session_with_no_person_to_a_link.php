<?php

/*
 * Only a link's sign-in session may stand for an address (docs/design.md R56, API-19).
 *
 * The check made with the link tables let a session of any kind name an address and no person, or a
 * person and an address both. A session that names no person is answered live with none of a person's
 * checks, so only a link's may: the check is replaced, under the same name, by one that holds a session
 * to exactly one of a person and an address, and a session with no person to the kind `link`. Every
 * session already made keeps it, since only an exchange of a link to an address ever left out the person.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Replace the check of a session's person and address.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE sign_in_sessions DROP CONSTRAINT sign_in_sessions_person_or_address');
        DB::statement("ALTER TABLE sign_in_sessions ADD CONSTRAINT sign_in_sessions_person_or_address CHECK ((person_id IS NULL) <> (address IS NULL) AND (person_id IS NOT NULL OR kind = 'link'))");
    }
};
