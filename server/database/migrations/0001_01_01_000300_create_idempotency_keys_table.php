<?php

/*
 * The idempotency keys (docs/design.md API-4): the first answer to each caller's Idempotency-Key on each
 * operation, so a repeat is answered with it. A working table, written only by
 * App\Services\Api\IdempotencyKeyStore; the body is kept encrypted, since an answer can carry a secret
 * shown once. A key's row counts for the hours a setting gives.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table.
     */
    public function up(): void
    {
        Schema::create('idempotency_keys', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->text('caller');
            $table->text('operation_id');
            $table->text('key');
            $table->text('request_fingerprint');
            $table->smallInteger('status');
            $table->text('content_type')->nullable();
            $table->text('body');
            $table->timestampTz('created_at');
            $table->unique(['caller', 'operation_id', 'key']);
        });
    }
};
