<?php

/*
 * The webhook queue keeps the sender's own id for a call, where its provider reads one (docs/design.md
 * SEC-26, INT-9, OPS-13): Slack's event id, the id Amazon's notice service gives a notice. A call that
 * arrives again with an id already stored for its provider, a sender's retry or a recorded call played
 * again inside its signature's window, is answered as taken and is neither stored nor worked again; the
 * unique index holds that rule. Rows stored before, and the calls of a provider that reads no id, have
 * none.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column and its index.
     */
    public function up(): void
    {
        Schema::table('incoming_webhooks', function (Blueprint $table): void {
            $table->text('sender_call_id')->nullable();
            $table->unique(['provider_id', 'sender_call_id']);
        });
    }
};
