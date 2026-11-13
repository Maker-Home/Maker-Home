<?php

/*
 * The integration keys part (docs/design.md API-17, API-22, PRM-12, INT-14, AUD-1, D154).
 *
 * integration_keys is a record, audited, with a public id: a named key for something that is not a
 * person. Beside the public id it has a short id of its own (short_code), part of the key's text, so that a
 * key is found by it and can be named in a list or a log without being shown. The key's secret is kept
 * only as its SHA-256 hash, a secret to the audit trail, which says only that it changed. It holds its
 * kind, the permissions it was given, the person who made it (by public id, as the audit trail names an
 * actor), an optional end, how often it is expected to call, and when it was revoked: revoking it ends
 * it now, so the row stays beside its audit entries. No column has a default (R51).
 *
 * key_activity is a working table: when each key last called, stamped at most once a minute so a busy
 * key writes little, and when its going quiet was announced, so quiet and heard are each announced
 * once. Neither is a fact about the key's record, so a call writes no audit entry.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the two tables.
     */
    public function up(): void
    {
        Schema::create('integration_keys', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('short_code')->unique();
            $table->text('name');
            $table->text('kind');
            $table->jsonb('permissions');
            $table->text('secret_hash');
            $table->timestampTz('ends_at', 6)->nullable();
            $table->integer('expected_every_seconds')->nullable();
            $table->text('made_by_person');
            $table->timestampTz('revoked_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index('revoked_at');
        });

        Schema::create('key_activity', function (Blueprint $table): void {
            $table->foreignId('integration_key_id')->primary()->constrained('integration_keys');
            $table->timestampTz('last_called_at', 6)->nullable();
            $table->timestampTz('quiet_announced_at', 6)->nullable();
        });
    }
};
