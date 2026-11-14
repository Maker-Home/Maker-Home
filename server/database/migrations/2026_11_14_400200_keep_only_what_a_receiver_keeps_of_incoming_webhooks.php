<?php

/*
 * The webhook queue keeps only what a call's receiver says is kept of it, encrypted (docs/design.md PAY-1,
 * PAY-3, LOG-3, OPS-13, R205), where it kept every body whole and in the clear.
 *
 * kept_body holds what the receiver kept of a call's body, encrypted under the master key; a refused call
 * keeps none. body_cleared_at says when what was kept was cleared, by this migration or by the daily
 * purge, which leaves the row of a call that names its sender's id so a second arrival is still known; a
 * cleared call cannot be replayed. record_key now holds a keyed digest of the plugin's key for the
 * record, never the key, which can be a token.
 *
 * Every call stored before is cleared: its body, its headers and its record's key are taken off it, and
 * one still waiting or failed is refused, since nothing of it is left to work. Nothing on the queue was
 * live, so nothing is lost. The column that held whole bodies goes.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Change the table and clear every call stored before.
     */
    public function up(): void
    {
        Schema::table('incoming_webhooks', function (Blueprint $table): void {
            $table->text('kept_body')->nullable();
            $table->timestampTz('body_cleared_at', 6)->nullable();
        });
        DB::statement(
            "UPDATE incoming_webhooks SET state = 'refused', processed_at = now(),
                last_error = 'Cleared: the system no longer keeps a call whole, so nothing of this one is left to work.'
             WHERE state IN ('waiting', 'failed')",
        );
        DB::statement('UPDATE incoming_webhooks SET headers = NULL, record_key = NULL, body_cleared_at = now()');
        Schema::table('incoming_webhooks', function (Blueprint $table): void {
            $table->dropColumn('body_base64');
        });
    }
};
