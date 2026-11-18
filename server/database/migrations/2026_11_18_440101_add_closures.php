<?php

/*
 * Closures (docs/design.md EVT-27): each period the board declares the organization closed, as for a storm,
 * `closures`, a record. A closure keeps its period, its reason, the board's announcement, who declared it,
 * and, once lifted, when, by whom and the reopening announcement. What a closure did to an event is that
 * event's own state and is kept nowhere here, and where a closure stands is worked out, never kept. No
 * column has a default and no foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of closures.
     */
    public function up(): void
    {
        Schema::create('closures', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->timestampTz('starts_at', 6);
            $table->timestampTz('ends_at', 6);
            $table->text('reason');
            $table->text('announcement');
            $table->foreignId('declared_by_person_id')->constrained('people');
            $table->timestampTz('lifted_at', 6)->nullable();
            $table->foreignId('lifted_by_person_id')->nullable()->constrained('people');
            $table->text('reopening_announcement')->nullable();
            $table->timestampsTz(6);

            $table->index('declared_by_person_id');
            $table->index('lifted_by_person_id');
        });
        DB::statement('ALTER TABLE closures ADD CONSTRAINT closures_period_ends_after_start CHECK (ends_at > starts_at)');
        DB::statement('ALTER TABLE closures ADD CONSTRAINT closures_lifted_whole CHECK ((lifted_at IS NULL) = (lifted_by_person_id IS NULL) AND (lifted_at IS NULL) = (reopening_announcement IS NULL))');
    }
};
