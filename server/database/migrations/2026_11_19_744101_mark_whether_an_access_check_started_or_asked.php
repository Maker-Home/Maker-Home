<?php

/*
 * The record of an access check keeps what the caller was doing (docs/design.md ACC-13, ACC-14): `start`,
 * a credential scanned and acted on, or `ask`, a check that acted on nothing. Every check before it was a
 * start. An ask about a person names the person and no type of credential, so a person without a type, and
 * an allowed check without one, are let in for an ask alone.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the action, and let an ask about a person name no type of credential.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE access_records ADD COLUMN action text NOT NULL DEFAULT 'start'");
        DB::statement('ALTER TABLE access_records ALTER COLUMN action DROP DEFAULT');
        DB::statement("ALTER TABLE access_records ADD CONSTRAINT access_records_action CHECK (action IN ('start', 'ask'))");
        DB::statement('ALTER TABLE access_records DROP CONSTRAINT access_records_allowed_names_a_person');
        DB::statement("ALTER TABLE access_records ADD CONSTRAINT access_records_allowed_names_a_person CHECK (NOT allowed OR (person_id IS NOT NULL AND (credential_type IS NOT NULL OR action = 'ask')))");
        DB::statement('ALTER TABLE access_records DROP CONSTRAINT access_records_type_with_its_person');
        DB::statement("ALTER TABLE access_records ADD CONSTRAINT access_records_type_with_its_person CHECK ((credential_type IS NULL OR person_id IS NOT NULL) AND (person_id IS NULL OR credential_type IS NOT NULL OR action = 'ask'))");
    }
};
