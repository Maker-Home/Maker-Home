<?php

/*
 * The moment an idempotency key's first answer was kept is stored to the microsecond, as the store
 * writes it (docs/design.md API-4). At whole seconds PostgreSQL rounded a moment of half a second or
 * more up to the next second, so an answer could read as kept later than it was: the daily purge left
 * it a second past its hours, and a repeat could still be answered from it.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Widen the column.
     */
    public function up(): void
    {
        Schema::table('idempotency_keys', function (Blueprint $table): void {
            $table->timestampTz('created_at', 6)->change();
        });
    }
};
