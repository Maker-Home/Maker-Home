<?php

/*
 * The record of an access check says whether the waiver was not asked (docs/design.md MIG-24, ACC-13):
 * a member who came from the import, in good standing, before the day such members are asked for it at
 * doors and tools. Every record there already asked it, as the column is added, and the column keeps no
 * default, since a check always says (R51). A record that did not ask names a person.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the fact.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE access_records ADD COLUMN waiver_not_asked boolean NOT NULL DEFAULT false');
        DB::statement('ALTER TABLE access_records ALTER COLUMN waiver_not_asked DROP DEFAULT');
        DB::statement('ALTER TABLE access_records ADD CONSTRAINT access_records_waiver_not_asked_names_a_person CHECK (NOT waiver_not_asked OR person_id IS NOT NULL)');
    }
};
