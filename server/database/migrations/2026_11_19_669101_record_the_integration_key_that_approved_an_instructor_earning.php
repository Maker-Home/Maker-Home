<?php

/*
 * The integration key that approved a line of what an instructor earned (docs/design.md INS-5, API-22): a
 * key given the permission to manage instructor pay approves a line, and the approval records the key.
 * `approved_by_person_id` may now be null, and the table gains `approved_by_integration_key_id`. An
 * approval is always given by someone, never by the system, so exactly one of the two is set. Every row on
 * file keeps its person and names no key. No foreign key acts (R51). Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the key's column beside the person's, and hold that exactly one of them is set.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE instructor_earning_approvals ALTER COLUMN approved_by_person_id DROP NOT NULL');
        if (! Schema::hasColumn('instructor_earning_approvals', 'approved_by_integration_key_id')) {
            Schema::table('instructor_earning_approvals', function (Blueprint $table): void {
                $table->foreignId('approved_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('approved_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE instructor_earning_approvals DROP CONSTRAINT IF EXISTS instructor_earning_approvals_one_approved_by');
        DB::statement('ALTER TABLE instructor_earning_approvals ADD CONSTRAINT instructor_earning_approvals_one_approved_by CHECK ((approved_by_person_id IS NULL) <> (approved_by_integration_key_id IS NULL))');
    }
};
