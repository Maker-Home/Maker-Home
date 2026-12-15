<?php

/*
 * The links a program lists of its own (docs/design.md EVT-11): each a title and a web address, a video every
 * session of it uses or a page to read before coming, in their order, with no limit on their count. A program
 * holds each place once. Like every record table, it has no default but its key and public id, and its reference
 * acts on nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the table of a program's links.
     */
    public function up(): void
    {
        Schema::create('program_links', function (Blueprint $links): void {
            $links->id();
            $links->text('public_id')->unique();
            $links->foreignId('program_id')->constrained('programs');
            $links->integer('position');
            $links->text('title');
            $links->text('url');
            $links->timestampsTz(6);

            $links->unique(['program_id', 'position']);
        });
        DB::statement('ALTER TABLE program_links ADD CONSTRAINT program_links_position_in_bounds CHECK (position >= 0)');
    }
};
