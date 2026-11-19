<?php

/*
 * Event listings (docs/design.md EVT-13, EVT-38, QUE-3): `event_listings`, a record, one row for an event
 * and a place it is posted to, the place being a plugin. A row is written when the event is published, for
 * each place it is posted to, and keeps what that place was last told: the place's own id for the listing
 * and its address there, a digest of what was posted, when and by whom, when it was canceled there, whether
 * the place takes it only by hand, the words of the last failure, and the round, which a switch back on
 * raises. `chosen_posted` is what whoever manages the event chose for the place, and null follows the
 * default. Whether a listing is due, waits or failed is worked out, never kept. At most one of the two who
 * marked it posted is set, since the system posts with neither. No column has a default and no foreign key
 * acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of event listings.
     */
    public function up(): void
    {
        if (Schema::hasTable('event_listings')) {
            return;
        }
        Schema::create('event_listings', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('event_id')->constrained('events');
            $table->foreignId('plugin_id')->constrained('plugins');
            $table->boolean('chosen_posted')->nullable();
            $table->text('outside_reference')->nullable();
            $table->text('address')->nullable();
            $table->text('posted_digest')->nullable();
            $table->timestampTz('posted_at', 6)->nullable();
            $table->foreignId('posted_by_person_id')->nullable()->constrained('people');
            $table->foreignId('posted_by_integration_key_id')->nullable()->constrained('integration_keys');
            $table->timestampTz('canceled_at', 6)->nullable();
            $table->boolean('by_hand');
            $table->text('failure')->nullable();
            $table->integer('round');
            $table->timestampsTz(6);

            $table->unique(['event_id', 'plugin_id']);
            $table->index('plugin_id');
            $table->index('posted_by_person_id');
            $table->index('posted_by_integration_key_id');
        });
        DB::statement('ALTER TABLE event_listings ADD CONSTRAINT event_listings_one_posted_by CHECK (posted_by_person_id IS NULL OR posted_by_integration_key_id IS NULL)');
        DB::statement('ALTER TABLE event_listings ADD CONSTRAINT event_listings_round_counts CHECK (round >= 1)');
    }
};
