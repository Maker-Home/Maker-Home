<?php

/*
 * The links an event lists of its own (docs/design.md EVT-11, EVT-15): each a title and a web address, an
 * instructor's slides or a video, twenty at most for an event, in their order. An event holds each place once.
 * Like every record table, it has no default but its key and public id, and its reference acts on nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the table of an event's links.
     */
    public function up(): void
    {
        Schema::create('event_links', function (Blueprint $links): void {
            $links->id();
            $links->text('public_id')->unique();
            $links->foreignId('event_id')->constrained('events');
            $links->integer('position');
            $links->text('title');
            $links->text('address');
            $links->timestampsTz(6);

            $links->unique(['event_id', 'position']);
        });
        DB::statement('ALTER TABLE event_links ADD CONSTRAINT event_links_position_in_bounds CHECK (position BETWEEN 0 AND 19)');
    }
};
