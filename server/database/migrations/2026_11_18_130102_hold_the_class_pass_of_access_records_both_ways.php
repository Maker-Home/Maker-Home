<?php

/*
 * The class pass on the access record, both ways (docs/design.md EVT-37, ACC-13): a record of a class
 * pass names the pass shown, and a record of any other type, or of nobody's credential, names none. The
 * check that held only the second way is replaced by one that holds both.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Replace the check with one that holds both ways.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE access_records DROP CONSTRAINT access_records_class_pass_with_its_type');
        DB::statement("ALTER TABLE access_records ADD CONSTRAINT access_records_class_pass_with_its_type CHECK ((class_pass_id IS NOT NULL) = (credential_type IS NOT DISTINCT FROM 'classPass'))");
    }
};
