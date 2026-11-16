<?php

/*
 * An event's waitlist (docs/design.md EVT-31): each place on it, `event_waitlist_entries`, a record. A
 * place is a person's, or an address's alone for one made without signing in, never both; it asks some
 * seats, keeps a digest of the caller's address it was made from, and keeps the offer of a seat while one
 * stands: until when, whether it is shared with every place that fits, and when its reminder was sent. It
 * counts the offers it let run out, and ends once, as accepted or left, by whom, with the purchase it
 * opened. Where it stands and its place in line are worked out when asked. One place not ended is held for
 * one person, and for one address, at one event, by the database. No column has a default and no foreign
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
     * Make the table of the places on waitlists.
     */
    public function up(): void
    {
        Schema::create('event_waitlist_entries', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('event_id')->constrained('events');
            $table->foreignId('person_id')->nullable()->constrained('people');
            $table->text('address')->nullable();
            $table->text('caller_digest');
            $table->integer('quantity');
            $table->timestampTz('offer_expires_at', 6)->nullable();
            $table->boolean('offer_shared');
            $table->timestampTz('offer_reminded_at', 6)->nullable();
            $table->integer('offers_missed');
            $table->timestampTz('ended_at', 6)->nullable();
            $table->text('ended_as')->nullable();
            $table->foreignId('ended_by_person_id')->nullable()->constrained('people');
            $table->foreignId('purchase_id')->nullable()->constrained('purchases');
            $table->timestampsTz(6);

            $table->index('event_id');
            $table->index('person_id');
        });
        DB::statement('ALTER TABLE event_waitlist_entries ADD CONSTRAINT event_waitlist_entries_one_holder CHECK ((person_id IS NULL) <> (address IS NULL))');
        DB::statement('ALTER TABLE event_waitlist_entries ADD CONSTRAINT event_waitlist_entries_address_lower CHECK (address IS NULL OR address = lower(address))');
        DB::statement('ALTER TABLE event_waitlist_entries ADD CONSTRAINT event_waitlist_entries_quantity_range CHECK (quantity BETWEEN 1 AND 9)');
        DB::statement('ALTER TABLE event_waitlist_entries ADD CONSTRAINT event_waitlist_entries_missed_positive CHECK (offers_missed >= 0)');
        DB::statement("ALTER TABLE event_waitlist_entries ADD CONSTRAINT event_waitlist_entries_ended_as_known CHECK ((ended_at IS NULL AND ended_as IS NULL) OR (ended_at IS NOT NULL AND ended_as IN ('accepted', 'left')))");
        DB::statement('CREATE UNIQUE INDEX event_waitlist_entries_one_per_person ON event_waitlist_entries (event_id, person_id) WHERE ended_at IS NULL AND person_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX event_waitlist_entries_one_per_address ON event_waitlist_entries (event_id, address) WHERE ended_at IS NULL AND address IS NOT NULL');
    }
};
