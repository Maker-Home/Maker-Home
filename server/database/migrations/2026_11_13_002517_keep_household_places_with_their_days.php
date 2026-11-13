<?php

/*
 * Each place in a household is kept with its first and last day (docs/design.md MEM-2, MEM-17), so the
 * system can say who was in a household on any day, and standing for a past day reads the household as
 * it was then. A person who leaves keeps their row, with the last day they were in it; the place they
 * hold now is the one with no last day, and a person holds at most one of those, which a partial unique
 * index holds in place of the unique person it replaces.
 *
 * A place made before this was kept is given the day its row was made, in UTC, as its first day: the
 * nearest fact on file.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the two days, fill the first for the places on file, and move the one-place rule onto the
     * places held now.
     */
    public function up(): void
    {
        Schema::table('household_members', function (Blueprint $table): void {
            $table->date('first_day')->nullable();
            $table->date('last_day')->nullable();
        });
        DB::statement("UPDATE household_members SET first_day = (created_at AT TIME ZONE 'UTC')::date");
        DB::statement('ALTER TABLE household_members ALTER COLUMN first_day SET NOT NULL');
        DB::statement('ALTER TABLE household_members ADD CONSTRAINT household_members_days_in_order CHECK (last_day IS NULL OR last_day >= first_day)');
        Schema::table('household_members', function (Blueprint $table): void {
            $table->dropUnique(['person_id']);
            $table->index('person_id');
        });
        DB::statement('CREATE UNIQUE INDEX household_members_one_place_now ON household_members (person_id) WHERE last_day IS NULL');
    }
};
