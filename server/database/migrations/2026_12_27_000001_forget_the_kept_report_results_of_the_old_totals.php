<?php

/*
 * A money column of a report is totaled as one amount, in the organization's one currency (API-6, REP-3).
 * A run's kept result may hold its totals as a list of amounts, one for each currency, a shape the code does
 * not read, so every run that holds a result is deleted. A run is working state kept for a time, and is run
 * again on request.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Delete every run that holds a kept result.
     */
    public function up(): void
    {
        DB::table('report_runs')->whereNotNull('result')->delete();
    }
};
