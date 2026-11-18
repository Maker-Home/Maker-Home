<?php

/*
 * What each instructor earned for a class (docs/design.md INS-4, INS-5, P7): `instructor_earnings`, a line
 * for one instructor and one class, its type `pay` or `correction`, its amount with its sign, the line a
 * correction corrects, the reason, who made it (null for the system) and the facts it was worked from;
 * and `instructor_earning_approvals`, one for an earning at most, by the person who approved it. Both are
 * records kept as written: a merge of two people moves a column that names the person merged and changes
 * nothing else. A line the system worked out holds its facts: the terms applied, the meetings, the
 * seconds scheduled and taught, the head count, the fees collected and the instructor's percent; a
 * correction made by hand holds none. An earning's status is worked out from its approval, never stored.
 * No column has a default and no foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the two tables.
     */
    public function up(): void
    {
        $table = 'instructor_earnings';
        Schema::create($table, static function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->text('public_id')->unique();
            $blueprint->foreignId('person_id')->constrained('people');
            $blueprint->foreignId('event_id')->constrained('events');
            $blueprint->text('type');
            $blueprint->bigInteger('amount');
            $blueprint->text('currency');
            $blueprint->foreignId('corrects_earning_id')->nullable()->constrained('instructor_earnings');
            $blueprint->text('reason')->nullable();
            $blueprint->foreignId('made_by_person_id')->nullable()->constrained('people');
            $blueprint->boolean('worked_out');
            $blueprint->text('terms_type')->nullable();
            $blueprint->bigInteger('terms_amount')->nullable();
            $blueprint->text('terms_per')->nullable();
            $blueprint->text('terms_hours')->nullable();
            $blueprint->integer('terms_percent')->nullable();
            $blueprint->boolean('terms_materials_fee_counts')->nullable();
            $blueprint->integer('meetings')->nullable();
            $blueprint->bigInteger('scheduled_seconds')->nullable();
            $blueprint->bigInteger('taught_seconds')->nullable();
            $blueprint->integer('head_count')->nullable();
            $blueprint->bigInteger('fees_collected')->nullable();
            $blueprint->integer('share_percent')->nullable();
            $blueprint->timestampsTz(6);

            $blueprint->index(['event_id', 'person_id']);
            $blueprint->index('person_id');
            $blueprint->index('made_by_person_id');
        });
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_type_known CHECK (type IN ('pay', 'correction'))");
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_correction_names_its_line CHECK ((corrects_earning_id IS NULL) = (type = 'pay') AND (reason IS NULL) = (type = 'pay'))");
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_pay_is_worked_out CHECK (type <> 'pay' OR (worked_out AND made_by_person_id IS NULL AND amount >= 0))");
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_worked_out_by_the_system CHECK (NOT worked_out OR made_by_person_id IS NULL)");
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_facts_with_working_out CHECK (worked_out = (terms_type IS NOT NULL AND meetings IS NOT NULL AND scheduled_seconds IS NOT NULL AND taught_seconds IS NOT NULL AND head_count IS NOT NULL AND fees_collected IS NOT NULL AND share_percent IS NOT NULL) AND (worked_out OR (terms_amount IS NULL AND terms_per IS NULL AND terms_hours IS NULL AND terms_percent IS NULL AND terms_materials_fee_counts IS NULL)))");
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_terms_paid CHECK (terms_type IS NULL OR terms_type IN ('flat', 'hourly', 'perAttendee', 'feePercent'))");
        $approvals = 'instructor_earning_approvals';
        Schema::create($approvals, static function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->text('public_id')->unique();
            $blueprint->foreignId('instructor_earning_id')->unique()->constrained('instructor_earnings');
            $blueprint->foreignId('approved_by_person_id')->constrained('people');
            $blueprint->timestampsTz(6);

            $blueprint->index('approved_by_person_id');
        });
    }
};
