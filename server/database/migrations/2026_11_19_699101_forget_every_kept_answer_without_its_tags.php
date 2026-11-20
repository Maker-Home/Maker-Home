<?php

/*
 * Every record an answer holds carries its version tag, `etag` (docs/design.md API-26), a field every
 * answer now requires, so every answer kept for a repeat, which holds the shape of before, is forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Forget every kept answer, each of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->delete();
    }
};
