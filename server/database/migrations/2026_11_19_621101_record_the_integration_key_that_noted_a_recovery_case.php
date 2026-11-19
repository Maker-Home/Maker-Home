<?php

/*
 * The integration key that wrote a note on a case of a failed payment (docs/design.md PAY-26, API-22): a
 * key given the permission to work recovery cases writes notes on them, and the note records the key as
 * who wrote it. `written_by_person_id` may now be null, and the table gains
 * `written_by_integration_key_id`. A note is always written by someone, so a check holds that exactly one
 * of the two is set. Every row on file keeps its person and names no key. No foreign key acts (R51). Safe
 * to run again.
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
        DB::statement('ALTER TABLE recovery_case_notes ALTER COLUMN written_by_person_id DROP NOT NULL');
        if (! Schema::hasColumn('recovery_case_notes', 'written_by_integration_key_id')) {
            Schema::table('recovery_case_notes', function (Blueprint $table): void {
                $table->foreignId('written_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('written_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE recovery_case_notes DROP CONSTRAINT IF EXISTS recovery_case_notes_one_written_by');
        DB::statement('ALTER TABLE recovery_case_notes ADD CONSTRAINT recovery_case_notes_one_written_by CHECK ((written_by_person_id IS NULL) <> (written_by_integration_key_id IS NULL))');
    }
};
