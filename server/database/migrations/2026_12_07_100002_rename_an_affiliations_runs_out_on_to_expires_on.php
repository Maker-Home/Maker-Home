<?php

/*
 * An affiliation's last day is named as widely used systems name it (docs/design.md MEM-23, D266): the column
 * `runs_out_on` becomes `expires_on`, and its index with it.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Rename the column and its index.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE affiliations RENAME COLUMN runs_out_on TO expires_on');
        DB::statement('ALTER INDEX affiliations_runs_out_on_index RENAME TO affiliations_expires_on_index');
    }
};
