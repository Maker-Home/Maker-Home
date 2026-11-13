<?php

/*
 * The webhook queue keeps less of what nobody proved, and more of what its provider needs (docs/design.md
 * OPS-13, SEC-26, INT-9).
 *
 * body_base64 may be null: the body of a refused call is kept only up to a small size, a setting, so a
 * caller with no proof cannot fill the disk. body_bytes says how large the body was, whether or not it is
 * kept; the rows already stored are given theirs. headers holds the headers the provider's manifest says
 * its calls need after the door, by lower-case name, so the job and a replay are handed them. The index on
 * received_at serves the daily purge of the calls that are done with.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Change the table.
     */
    public function up(): void
    {
        Schema::table('incoming_webhooks', function (Blueprint $table): void {
            $table->text('body_base64')->nullable()->change();
            $table->bigInteger('body_bytes')->nullable();
            $table->jsonb('headers')->nullable();
            $table->index('received_at');
        });
        DB::statement("UPDATE incoming_webhooks SET body_bytes = length(decode(body_base64, 'base64')) WHERE body_bytes IS NULL");
        Schema::table('incoming_webhooks', function (Blueprint $table): void {
            $table->bigInteger('body_bytes')->nullable(false)->change();
        });
    }
};
