<?php

/*
 * Who did two steps of bringing a person on, and when (docs/design.md MEM-22, MEM-13, ACC-18):
 * `person_orientation_photos` gains `taken_by_person_id`, the person who set the picture on record now, and
 * `taken_at`, when they set it; `access_cards` gains `assigned_by_person_id`, the person who assigned the
 * card. Each reference is null for every row there before, and for a card or a picture set with no person
 * calling. `taken_at` is filled for every photo there from when its record last changed, which is when
 * its picture was last set, and is required from then on. Neither reference acts on anything (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the three columns.
     */
    public function up(): void
    {
        Schema::table('person_orientation_photos', function (Blueprint $table): void {
            $table->foreignId('taken_by_person_id')->nullable()->constrained('people');
            $table->index('taken_by_person_id');
            $table->timestampTz('taken_at', 6)->nullable();
        });
        DB::statement('UPDATE person_orientation_photos SET taken_at = updated_at');
        DB::statement('ALTER TABLE person_orientation_photos ALTER COLUMN taken_at SET NOT NULL');
        Schema::table('access_cards', function (Blueprint $table): void {
            $table->foreignId('assigned_by_person_id')->nullable()->constrained('people');
            $table->index('assigned_by_person_id');
        });
    }
};
