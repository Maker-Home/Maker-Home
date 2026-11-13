<?php

/*
 * The webhook queue (docs/design.md OPS-13, INT-9, D164): every call a provider's outside system made,
 * as it arrived, and where its processing stands. A working table, written only by
 * App\Services\IncomingWebhooks\IncomingWebhookRows.
 *
 * The body is kept byte for byte, written in base64 so that no byte of it is read as anything. record_key names the record the call is about, by the provider's own
 * key; a refused call names none. Calls about one record of one provider are worked in the order of id,
 * which is the order they arrived: the index serves that walk. proven is false for a call refused at the
 * door, and for one stored to be proven by asking its sender back until the job has done so.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table and its indexes.
     */
    public function up(): void
    {
        Schema::create('incoming_webhooks', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->text('public_id')->unique();
            $table->foreignId('provider_id')->constrained('providers')->restrictOnDelete()->restrictOnUpdate();
            $table->text('record_key')->nullable();
            $table->text('state');
            $table->boolean('proven');
            $table->text('content_type')->nullable();
            $table->text('body_base64');
            $table->integer('attempts');
            $table->text('last_error')->nullable();
            $table->timestampTz('received_at', 6);
            $table->timestampTz('processed_at', 6)->nullable();

            $table->index(['provider_id', 'record_key', 'id']);
            $table->index(['state', 'id']);
        });
    }
};
