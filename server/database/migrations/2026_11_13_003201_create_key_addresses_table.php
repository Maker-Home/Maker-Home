<?php

/*
 * The integration keys part (docs/design.md API-22, SEC-28, SEC-7, AUD-1, D154): the addresses each key
 * has called from, so a call from an address the key has not called from before counts a security event,
 * and how many calls it made from each, each day, for the alert on a volume far from a key's norm.
 *
 * key_addresses is a working table, as security_events is: one row for a key, an address and a day (the
 * UTC day), the address as a rate limit counts it (an IPv6 address by its /64), with the number of calls
 * and the first and last of them. Nothing in it is a fact about the key's record, so a call writes no
 * audit entry.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table.
     */
    public function up(): void
    {
        Schema::create('key_addresses', function (Blueprint $table): void {
            $table->foreignId('integration_key_id')->constrained('integration_keys');
            $table->text('address');
            $table->date('day');
            $table->integer('calls');
            $table->timestampTz('first_at', 6);
            $table->timestampTz('last_at', 6);

            $table->primary(['integration_key_id', 'address', 'day']);
        });
        DB::statement('ALTER TABLE key_addresses ADD CONSTRAINT key_addresses_calls_positive CHECK (calls > 0)');
    }
};
