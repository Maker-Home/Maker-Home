<?php

/*
 * The record of migrations keeps the moment each one applied (docs/design.md ADM-17, OPS-11). Laravel's
 * record, `migrations`, a working table, gains `applied_at`, in UTC, written with a migration's row by the
 * code that records it ({@see \App\Services\Database\MigrationRecord}). It is left empty for every
 * migration applied before this one, since no moment was ever recorded for them, and has no default.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column.
     */
    public function up(): void
    {
        Schema::table('migrations', function (Blueprint $table): void {
            $table->timestampTz('applied_at', 6)->nullable();
        });
    }
};
