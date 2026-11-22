<?php

/*
 * An announcement is kept in persistent places from its start to its end (docs/design.md MSG-12), such as a
 * channel's description, which a message transport reads and writes.
 *
 * A holding (`persistent_place_holdings`) is one stretch in which the system holds a place: the message
 * transport and its own id for the place, the most characters the place holds as the transport listed it
 * when the stretch began, the text the place held before (`held_before`), the text last handed to the
 * transport (`written_text`), the text the transport answered it then held (`shown_text`), when a person
 * was found to have changed the place, when and why it failed, and when the stretch ended. At most one
 * stretch of a place is open at a time.
 *
 * A tick (`announcement_persistent_places`) is one persistent place an announcement was posted to: the
 * transport, its id for the place, the name it listed for it at the post, and the holding the place was
 * taken into for it, null until the job that keeps the places first takes it into one.
 *
 * What a place should hold, and where each announcement stands at a place, are worked out and never kept.
 * Like every record table, both have no default but their key and public id, and their references act on
 * nothing (R51).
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
        Schema::create('persistent_place_holdings', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('plugin_id')->constrained('plugins');
            $table->text('place');
            $table->integer('most')->nullable();
            $table->text('held_before')->nullable();
            $table->text('written_text')->nullable();
            $table->text('shown_text')->nullable();
            $table->timestampTz('left_changed_at', 6)->nullable();
            $table->timestampTz('failed_at', 6)->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestampTz('ended_at', 6)->nullable();
            $table->timestampsTz(6);
        });
        DB::statement('ALTER TABLE persistent_place_holdings ADD CONSTRAINT persistent_place_holdings_most_positive CHECK (most IS NULL OR most > 0)');
        DB::statement('ALTER TABLE persistent_place_holdings ADD CONSTRAINT persistent_place_holdings_failure_has_reason CHECK ((failed_at IS NULL) = (failure_reason IS NULL))');
        DB::statement('CREATE UNIQUE INDEX persistent_place_holdings_one_open ON persistent_place_holdings (plugin_id, place) WHERE ended_at IS NULL');

        Schema::create('announcement_persistent_places', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('announcement_id')->constrained('announcements');
            $table->foreignId('plugin_id')->constrained('plugins');
            $table->text('place');
            $table->text('name');
            $table->foreignId('holding_id')->nullable()->constrained('persistent_place_holdings');
            $table->timestampsTz(6);

            $table->unique(['announcement_id', 'plugin_id', 'place']);
            $table->index(['plugin_id', 'place']);
            $table->index('holding_id');
        });
    }
};
