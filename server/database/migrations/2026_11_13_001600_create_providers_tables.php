<?php

/*
 * The provider registry's tables (docs/design.md INT-2, INT-6, INT-11, INT-15, SEC-25).
 *
 * providers: an installed provider's record, made the first time an admin changes it, with the state
 * the admin gave it. provider_settings: the value each declared setting was given, a secret's encrypted.
 * provider_store_entries: what each provider keeps in its own store. The three are records, audited, each
 * with a public id, and the two that hang from a provider refer to its record without cascading.
 *
 * provider_faults: each time a provider threw, timed out or answered nonsense at the boundary of its
 * contract. A working table, written only by App\Services\Integrations\ProviderFaults, and kept even when
 * the call that faulted is rolled back. Rows are purged by age, a setting.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the tables.
     */
    public function up(): void
    {
        Schema::create('providers', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('name')->unique();
            $table->text('state');
            $table->timestampsTz(6);
        });
        Schema::create('provider_settings', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('provider_id')->constrained('providers')->restrictOnDelete()->restrictOnUpdate();
            $table->text('key');
            $table->text('value')->nullable();
            $table->text('encrypted_value')->nullable();
            $table->timestampsTz(6);

            $table->unique(['provider_id', 'key']);
        });
        Schema::create('provider_store_entries', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('provider_id')->constrained('providers')->restrictOnDelete()->restrictOnUpdate();
            $table->text('key');
            $table->jsonb('value');
            $table->timestampsTz(6);

            $table->unique(['provider_id', 'key']);
        });
        Schema::create('provider_faults', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->text('public_id')->unique();
            $table->foreignId('provider_id')->constrained('providers')->restrictOnDelete()->restrictOnUpdate();
            $table->text('kind');
            $table->text('summary');
            $table->text('request_id')->nullable();
            $table->timestampTz('occurred_at', 6);

            $table->index(['provider_id', 'id']);
            $table->index('occurred_at');
        });
    }
};
