<?php

/*
 * Which queue connection each worker that says its master key drains (docs/design.md SEC-64, R214). A
 * worker says its key only between jobs, and a job may run for as long as its connection waits before it
 * hands the job to another worker: an hour's import run on its own connection. So a row is counted for
 * its own connection's time, and the row names the connection. The scheduler drains none, and its row
 * names none. The rows written before name none and are counted as the scheduler's are, for the default
 * connection's time, until the next report of each worker names its connection.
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
        Schema::table('process_master_keys', function (Blueprint $table): void {
            $table->text('connection')->nullable();
        });
    }
};
