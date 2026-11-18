<?php

/*
 * What a class keeps of how its instructors are paid when its attendance is submitted (docs/design.md
 * INS-3, INS-4, P7): `event_submitted_pay_arrangements`, one for a class at most, the terms in force at that
 * moment, its type null where none was set, whether they were its course's and whether the shares were
 * equal parts; and `event_submitted_pay_shares`, each instructor's percent in force then. Both are records
 * kept as written: a merge of two people moves a share to the person kept and changes nothing else, so a
 * class may then have two shares of one person, which are read together. The terms hold what their type
 * needs and nothing it does not, as the arrangements' own tables hold them. A class submitted before this
 * migration keeps nothing, and is read as before. No column has a default and no foreign key acts (R51).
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
        $table = 'event_submitted_pay_arrangements';
        Schema::create($table, static function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->text('public_id')->unique();
            $blueprint->foreignId('event_id')->unique()->constrained('events');
            $blueprint->text('type')->nullable();
            $blueprint->bigInteger('amount')->nullable();
            $blueprint->text('currency')->nullable();
            $blueprint->text('per')->nullable();
            $blueprint->text('hours')->nullable();
            $blueprint->integer('percent')->nullable();
            $blueprint->boolean('materials_fee_counts')->nullable();
            $blueprint->boolean('from_course');
            $blueprint->boolean('shares_equal');
            $blueprint->timestampsTz(6);
        });
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_type_known CHECK (type IS NULL OR type IN ('none', 'flat', 'hourly', 'perAttendee', 'feePercent'))");
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_none_set_is_bare CHECK (type IS NOT NULL OR (amount IS NULL AND per IS NULL AND hours IS NULL AND percent IS NULL AND materials_fee_counts IS NULL AND NOT from_course))");
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_amount_whole CHECK ((amount IS NULL) = (currency IS NULL) AND (amount IS NULL OR amount >= 0))");
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_amount_for_its_types CHECK (type IS NULL OR (amount IS NOT NULL) = (type IN ('flat', 'hourly', 'perAttendee')))");
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_per_for_flat CHECK ((type IS NULL OR (per IS NOT NULL) = (type = 'flat')) AND (per IS NULL OR per IN ('class', 'meeting')))");
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_hours_for_hourly CHECK ((type IS NULL OR (hours IS NOT NULL) = (type = 'hourly')) AND (hours IS NULL OR hours IN ('scheduled', 'taught')))");
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_percent_for_fees CHECK ((type IS NULL OR ((percent IS NOT NULL) = (type = 'feePercent') AND (materials_fee_counts IS NOT NULL) = (type = 'feePercent'))) AND (percent IS NULL OR percent BETWEEN 1 AND 100))");
        Schema::create('event_submitted_pay_shares', static function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->text('public_id')->unique();
            $blueprint->foreignId('event_id')->constrained('events');
            $blueprint->foreignId('person_id')->constrained('people');
            $blueprint->integer('percent');
            $blueprint->timestampsTz(6);

            $blueprint->index('event_id');
            $blueprint->index('person_id');
        });
        DB::statement('ALTER TABLE event_submitted_pay_shares ADD CONSTRAINT event_submitted_pay_shares_percent_whole CHECK (percent BETWEEN 0 AND 100)');
    }
};
