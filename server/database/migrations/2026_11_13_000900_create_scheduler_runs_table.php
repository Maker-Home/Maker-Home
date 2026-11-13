<?php

/*
 * The scheduler's row for every run (docs/design.md OPS-12, D163, AUD-1): which job, its status, the
 * host and process id it ran in, its start and end, and its error when it failed. A working table,
 * written only by App\Services\Scheduling\SchedulerRuns. A run of a job a person scheduled names that
 * job by its public id, which stays on the row after a one-off job's row is removed. The public id is
 * the run's id in the API. Rows older than a week are purged by a scheduled job.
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
        Schema::create('scheduler_runs', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->text('public_id')->unique();
            $table->text('job');
            $table->text('scheduled_job_id')->nullable();
            $table->text('status');
            $table->text('host');
            $table->integer('process_id');
            $table->timestampTz('started_at', 6);
            $table->timestampTz('ended_at', 6)->nullable();
            $table->text('error')->nullable();

            $table->index(['job', 'started_at']);
            $table->index(['scheduled_job_id', 'started_at']);
            $table->index('started_at');
        });
        DB::statement("ALTER TABLE scheduler_runs ADD CONSTRAINT scheduler_runs_status_known CHECK (status IN ('running', 'succeeded', 'failed', 'skipped'))");
    }
};
