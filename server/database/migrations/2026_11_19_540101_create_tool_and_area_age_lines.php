<?php

/*
 * The age lines of tools and areas (docs/design.md AGE-4, PRM-13): a tool's line for an age band
 * (`tool_age_lines`) and an area's (`area_age_lines`) are rows of their own, as a course's are, named by
 * the age the band starts at, one for a band at most. A band with no row reads alone. A tool's or an area's
 * read gains its lines, so the answers kept for a repeat of making one, which hold the shape of before,
 * are forgotten.
 *
 * Like every record table, neither has a default but its key and public id, and their references act on
 * nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['createTool', 'createArea'];

    /**
     * Make the two tables, and forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        foreach (['tool_age_lines' => ['tool_id', 'tools'], 'area_age_lines' => ['area_id', 'areas']] as $name => [$column, $places]) {
            Schema::create($name, function (Blueprint $table) use ($column, $places): void {
                $table->id();
                $table->text('public_id')->unique();
                $table->foreignId($column)->constrained($places);
                $table->integer('from_age');
                $table->text('line');
                $table->timestampsTz(6);

                $table->unique([$column, 'from_age']);
            });
            DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_from_age_not_below_nothing CHECK (from_age >= 0)");
            DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_line_known CHECK (line IN ('alone', 'withGuardian', 'notAtAll'))");
        }
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
