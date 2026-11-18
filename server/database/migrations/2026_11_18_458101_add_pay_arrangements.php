<?php

/*
 * How the instructors of a class are paid (docs/design.md INS-3): `course_pay_arrangements`, one for a
 * course at most, which every class of it follows; `event_pay_arrangements`, one for a class at most, its
 * own in place of its course's; and `event_pay_shares`, the percent of each instructor of a class, one for a
 * class and a person. Each is a record. An arrangement holds its type and what that type needs and nothing
 * it does not, as the checks below hold it: an amount with its currency for `flat`, `hourly` and
 * `perAttendee`; for `flat`, whether it is for the class or each meeting; for `hourly`, the hours scheduled
 * or taught; for `feePercent`, a whole percent and whether the materials fee counts. A share is a whole
 * percent from 0 to 100. Which arrangement is in force, and the shares in force, are worked out when asked
 * and never stored. No column has a default and no foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the three tables.
     */
    public function up(): void
    {
        foreach (['course_pay_arrangements' => ['course_id', 'courses'], 'event_pay_arrangements' => ['event_id', 'events']] as $table => [$column, $of]) {
            Schema::create($table, function (Blueprint $blueprint) use ($column, $of): void {
                $blueprint->id();
                $blueprint->text('public_id')->unique();
                $blueprint->foreignId($column)->unique()->constrained($of);
                $blueprint->text('type');
                $blueprint->bigInteger('amount')->nullable();
                $blueprint->text('currency')->nullable();
                $blueprint->text('per')->nullable();
                $blueprint->text('hours')->nullable();
                $blueprint->integer('percent')->nullable();
                $blueprint->boolean('materials_fee_counts')->nullable();
                $blueprint->timestampsTz(6);
            });
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_type_known CHECK (type IN ('none', 'flat', 'hourly', 'perAttendee', 'feePercent'))");
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_amount_whole CHECK ((amount IS NULL) = (currency IS NULL) AND (amount IS NULL OR amount >= 0))");
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_amount_for_its_types CHECK ((amount IS NOT NULL) = (type IN ('flat', 'hourly', 'perAttendee')))");
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_per_for_flat CHECK ((per IS NOT NULL) = (type = 'flat') AND (per IS NULL OR per IN ('class', 'meeting')))");
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_hours_for_hourly CHECK ((hours IS NOT NULL) = (type = 'hourly') AND (hours IS NULL OR hours IN ('scheduled', 'taught')))");
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_percent_for_fees CHECK ((percent IS NOT NULL) = (type = 'feePercent') AND (materials_fee_counts IS NOT NULL) = (type = 'feePercent') AND (percent IS NULL OR percent BETWEEN 1 AND 100))");
        }
        Schema::create('event_pay_shares', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('event_id')->constrained('events');
            $table->foreignId('person_id')->constrained('people');
            $table->integer('percent');
            $table->timestampsTz(6);

            $table->unique(['event_id', 'person_id']);
            $table->index('person_id');
        });
        DB::statement('ALTER TABLE event_pay_shares ADD CONSTRAINT event_pay_shares_percent_whole CHECK (percent BETWEEN 0 AND 100)');
    }
};
