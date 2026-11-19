<?php

/*
 * The integration key that made a line of what an instructor earned by hand (docs/design.md INS-5,
 * API-22): a key given the permission to manage instructor pay sets an instructor's figure for a class, and
 * the correction it writes records the key. The table gains `made_by_integration_key_id` beside
 * `made_by_person_id`. A line the system worked out names nobody, so at most one of the two is set, and
 * the two checks that a line worked out names nobody, `instructor_earnings_pay_is_worked_out` and
 * `instructor_earnings_worked_out_by_the_system`, are made again to name the key's column too. Every row
 * on file keeps its person and names no key. No foreign key acts (R51). Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the key's column beside the person's, hold that at most one of them is set, and make the checks
     * of a line worked out again with both.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('instructor_earnings', 'made_by_integration_key_id')) {
            Schema::table('instructor_earnings', function (Blueprint $table): void {
                $table->foreignId('made_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('made_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE instructor_earnings DROP CONSTRAINT IF EXISTS instructor_earnings_one_made_by');
        DB::statement('ALTER TABLE instructor_earnings ADD CONSTRAINT instructor_earnings_one_made_by CHECK (made_by_person_id IS NULL OR made_by_integration_key_id IS NULL)');
        DB::statement('ALTER TABLE instructor_earnings DROP CONSTRAINT IF EXISTS instructor_earnings_pay_is_worked_out');
        DB::statement("ALTER TABLE instructor_earnings ADD CONSTRAINT instructor_earnings_pay_is_worked_out CHECK (type <> 'pay' OR (worked_out AND made_by_person_id IS NULL AND made_by_integration_key_id IS NULL AND amount >= 0))");
        DB::statement('ALTER TABLE instructor_earnings DROP CONSTRAINT IF EXISTS instructor_earnings_worked_out_by_the_system');
        DB::statement('ALTER TABLE instructor_earnings ADD CONSTRAINT instructor_earnings_worked_out_by_the_system CHECK (NOT worked_out OR (made_by_person_id IS NULL AND made_by_integration_key_id IS NULL))');
    }
};
