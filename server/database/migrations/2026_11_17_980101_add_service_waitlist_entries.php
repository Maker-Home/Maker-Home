<?php

/*
 * The waitlist of an extra service (docs/design.md SVC-10): each entry on it, `service_waitlist_entries`,
 * a record. An entry is one person's at one service; it keeps until when a unit is held for it while an
 * offer stands, counts the offers it let run out, and ends once, as accepted or left, by whom, with the
 * holding it opened. Where it stands and its position in line are worked out when asked. One entry not
 * ended is held for one person at one service, by the database. No column has a default and no foreign
 * key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of the entries on the waitlists of services.
     */
    public function up(): void
    {
        Schema::create('service_waitlist_entries', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('service_id')->constrained('services');
            $table->foreignId('person_id')->constrained('people');
            $table->timestampTz('offer_expires_at', 6)->nullable();
            $table->integer('offers_missed');
            $table->timestampTz('ended_at', 6)->nullable();
            $table->text('ended_as')->nullable();
            $table->foreignId('ended_by_person_id')->nullable()->constrained('people');
            $table->foreignId('service_holding_id')->nullable()->constrained('service_holdings');
            $table->timestampsTz(6);

            $table->index('service_id');
            $table->index('person_id');
        });
        DB::statement('ALTER TABLE service_waitlist_entries ADD CONSTRAINT service_waitlist_entries_missed_positive CHECK (offers_missed >= 0)');
        DB::statement("ALTER TABLE service_waitlist_entries ADD CONSTRAINT service_waitlist_entries_ended_as_known CHECK ((ended_at IS NULL AND ended_as IS NULL) OR (ended_at IS NOT NULL AND ended_as IN ('accepted', 'left')))");
        DB::statement('CREATE UNIQUE INDEX service_waitlist_entries_one_per_person ON service_waitlist_entries (service_id, person_id) WHERE ended_at IS NULL');
    }
};
