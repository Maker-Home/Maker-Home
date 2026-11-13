<?php

/*
 * The stored log (docs/design.md LOG-4, LOG-6): the log lines an admin searches by time, request id,
 * person and level, written as well as the configured destination and never in its place. A working
 * table, written only by App\Services\System\StoredLog, on a connection of its own so that a request
 * that is rolled back still leaves its lines. Rows older than a setting gives are purged daily. The level
 * is one of the contract's four; the context is JSON text of the line's named fields.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table and its indexes.
     */
    public function up(): void
    {
        Schema::create('log_entries', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->timestampTz('at', 6);
            $table->text('level');
            $table->text('message');
            $table->text('request_id')->nullable();
            $table->text('person_id')->nullable();
            $table->text('context');

            $table->index('at');
            $table->index('request_id');
            $table->index('person_id');
        });
        DB::statement("ALTER TABLE log_entries ADD CONSTRAINT log_entries_level CHECK (level IN ('debug', 'info', 'warning', 'error'))");
    }
};
