<?php

/*
 * The default of each place an event is posted to, by type of event (docs/design.md EVT-38):
 * `event_publisher_defaults`, a record, one row for a place and a type of event, the place being a plugin
 * and the type `class` or `generalEvent`, saying whether that place posts that type. A row is written only
 * when an admin sets the place's defaults, and a place with no row for a type posts it. No column has a
 * default and no foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of the places' defaults.
     */
    public function up(): void
    {
        if (Schema::hasTable('event_publisher_defaults')) {
            return;
        }
        Schema::create('event_publisher_defaults', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('plugin_id')->constrained('plugins');
            $table->text('event_type');
            $table->boolean('posted');
            $table->timestampsTz(6);

            $table->unique(['plugin_id', 'event_type']);
        });
        DB::statement("ALTER TABLE event_publisher_defaults ADD CONSTRAINT event_publisher_defaults_event_type CHECK (event_type IN ('class', 'generalEvent'))");
    }
};
