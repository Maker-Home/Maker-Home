<?php

/*
 * The hooks part (docs/design.md INT-7, INT-8, AUD-1, D154).
 *
 * hook_outbox is a working table: one row for each hook announced, written in the transaction of the
 * change behind it, beside the job that fans it out, so a hook exists if and only if its change does. The
 * payload is kept as the announcer gave it, split into ids, the names of the fields that changed and
 * plain facts; who caused it is kept by public id. A row is fanned out once.
 *
 * webhook_subscriptions is a record, audited, with a public id: an outside address and the hooks it
 * chose. Its signing secret is kept encrypted through the keyring, and the audit trail says only that it
 * changed. Removing a subscription ends it, so the row stays beside its audit entries and its deliveries.
 * No column has a default (R51).
 *
 * hook_deliveries is a working table: each delivery of one hook to one subscription, with the body as it
 * is sent, where it stands, its tries and the status the address last answered. One a hook a
 * subscription, so a fan-out run twice cannot deliver twice.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the three tables.
     */
    public function up(): void
    {
        Schema::create('hook_outbox', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->text('public_id')->unique();
            $table->text('name');
            $table->integer('version');
            $table->timestampTz('happened_at', 6);
            $table->jsonb('ids');
            $table->jsonb('changed_fields');
            $table->jsonb('facts');
            $table->text('request_id')->nullable();
            $table->text('caused_by_person')->nullable();
            $table->text('caused_by_integration_key')->nullable();
            $table->timestampTz('fanned_out_at', 6)->nullable();
            $table->timestampTz('created_at', 6);
        });

        Schema::create('webhook_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('address');
            $table->jsonb('hooks');
            $table->boolean('carries_personal_data');
            $table->text('encrypted_signing_secret');
            $table->timestampTz('removed_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index('removed_at');
        });

        Schema::create('hook_deliveries', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->text('public_id')->unique();
            $table->foreignId('webhook_subscription_id')->constrained('webhook_subscriptions');
            $table->foreignId('hook_outbox_id')->constrained('hook_outbox');
            $table->text('hook_name');
            $table->text('body');
            $table->text('state');
            $table->integer('attempts');
            $table->timestampTz('last_attempt_at', 6)->nullable();
            $table->timestampTz('next_attempt_at', 6)->nullable();
            $table->integer('last_status')->nullable();
            $table->timestampTz('delivered_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->unique(['hook_outbox_id', 'webhook_subscription_id']);
            $table->index(['webhook_subscription_id', 'delivered_at']);
            $table->index('state');
        });
        DB::statement("ALTER TABLE hook_deliveries ADD CONSTRAINT hook_deliveries_state CHECK (state IN ('waiting', 'delivered', 'failed'))");
        DB::statement('ALTER TABLE hook_deliveries ADD CONSTRAINT hook_deliveries_attempts CHECK (attempts >= 0)');
    }
};
