<?php

/*
 * A check-in tablet is pointed at one event (docs/design.md HW-11): `hardware` gains the event it is pointed
 * at, `pointed_event_id`, when it was pointed, `pointed_at`, and who pointed it, a person in
 * `pointed_by_person_id` or an integration key that called alone in `pointed_by_integration_key_id`. A
 * pointing is a person's or a key's act and never the system's, so at most one of the two is set, and none
 * of the three is set while the piece is pointed at nothing: `hardware_one_pointed_by` and
 * `hardware_pointed_whole` hold it. What the piece reaches now is read from these and the event's window at
 * each call, and nothing else is stored. Every row on file is pointed at nothing. No foreign key acts (R51).
 * Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the pointing's columns, and hold that they fit together.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('hardware', 'pointed_event_id')) {
            Schema::table('hardware', function (Blueprint $table): void {
                $table->foreignId('pointed_event_id')->nullable()->constrained('events');
                $table->timestampTz('pointed_at', 6)->nullable();
                $table->foreignId('pointed_by_person_id')->nullable()->constrained('people');
                $table->foreignId('pointed_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('pointed_event_id');
                $table->index('pointed_by_person_id');
                $table->index('pointed_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE hardware DROP CONSTRAINT IF EXISTS hardware_one_pointed_by');
        DB::statement('ALTER TABLE hardware ADD CONSTRAINT hardware_one_pointed_by CHECK (pointed_by_person_id IS NULL OR pointed_by_integration_key_id IS NULL)');
        DB::statement('ALTER TABLE hardware DROP CONSTRAINT IF EXISTS hardware_pointed_whole');
        DB::statement('ALTER TABLE hardware ADD CONSTRAINT hardware_pointed_whole CHECK ((pointed_event_id IS NULL) = (pointed_at IS NULL) AND (pointed_event_id IS NOT NULL OR (pointed_by_person_id IS NULL AND pointed_by_integration_key_id IS NULL)))');
    }
};
