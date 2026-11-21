<?php

/*
 * What a plan grants and when (docs/design.md MEM-3, ACC-16): the areas a plan grants (`plan_areas`), one row
 * for each area, and the weekly hours of a plan (`plan_hours`) and of an area (`area_hours`), each row one
 * period of one day, from the minute it opens to the minute it closes, in wall-clock time in the
 * organization's time zone. A plan with no area grants every area, and a plan or an area with no hours is
 * open at every hour, so every table starts empty.
 *
 * Like every record table, none has a default but its key and public id, and their references act on
 * nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The days a period can fall on, as the API names them. */
    private const string DAYS = "'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'";

    /**
     * Make the three tables.
     */
    public function up(): void
    {
        Schema::create('plan_areas', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('plan_id')->constrained('plans');
            $table->foreignId('area_id')->constrained('areas');
            $table->timestampsTz(6);

            $table->unique(['plan_id', 'area_id']);
        });
        foreach (['plan_hours' => ['plan_id', 'plans'], 'area_hours' => ['area_id', 'areas']] as $name => [$column, $owners]) {
            Schema::create($name, function (Blueprint $table) use ($column, $owners): void {
                $table->id();
                $table->text('public_id')->unique();
                $table->foreignId($column)->constrained($owners);
                $table->text('day_of_week');
                $table->integer('opens_minute');
                $table->integer('closes_minute');
                $table->timestampsTz(6);

                $table->index($column);
            });
            DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_day_of_week_known CHECK (day_of_week IN (".self::DAYS.'))');
            DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_opens_minute_in_the_day CHECK (opens_minute >= 0 AND opens_minute <= 1439)");
            DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_closes_minute_in_the_day CHECK (closes_minute >= 1 AND closes_minute <= 1440)");
            DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_closes_after_opens CHECK (closes_minute > opens_minute)");
        }
    }
};
