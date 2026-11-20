<?php

/*
 * An event's picture (docs/design.md EVT-38, SEC-17): `event_pictures`, the record an event's one picture
 * belongs to in the stored files, with the width and height its header gave when it was kept. An event has
 * at most one; the one event to a picture is checked at the end of the change, so a picture set in place of
 * another may stand beside it until the earlier one is removed in the same change. The picture's file is
 * the stored files', which name this record as its owner. Like every record table, none has a default but
 * its key and public id, and its reference acts on nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table.
     */
    public function up(): void
    {
        if (Schema::hasTable('event_pictures')) {
            return;
        }
        Schema::create('event_pictures', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('event_id')->constrained('events');
            $table->integer('width');
            $table->integer('height');
            $table->timestampsTz(6);
        });
        DB::statement('ALTER TABLE event_pictures ADD CONSTRAINT event_pictures_size_above_nothing CHECK (width > 0 AND height > 0)');
        DB::statement('ALTER TABLE event_pictures ADD CONSTRAINT event_pictures_one_per_event UNIQUE (event_id) DEFERRABLE INITIALLY DEFERRED');
    }
};
