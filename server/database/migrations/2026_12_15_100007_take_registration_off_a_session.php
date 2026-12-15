<?php

/*
 * A session states no registration of its own: how a person comes is its program's, read from the program at
 * each answer (docs/design.md EVT-1, EVT-28).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Drop the column, with its check.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE sessions DROP COLUMN registration');
    }
};
