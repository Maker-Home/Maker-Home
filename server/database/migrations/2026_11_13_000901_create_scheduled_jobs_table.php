<?php

/*
 * The jobs a person schedules (docs/design.md OPS-12, D134, AUD-4): a schedulable job by its key, its
 * arguments, one of the eight schedule names or once at a time, and who scheduled it. A record, audited,
 * with a public id. The arguments are a JSON object of plain values, checked against what the job
 * declares when the row is made and again before every run. The person is kept by their public id, as
 * the audit trail names an actor; a row the system made for itself, such as a migration's deferred
 * steps, names nobody. A one-off row is removed after it runs.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table.
     */
    public function up(): void
    {
        Schema::create('scheduled_jobs', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('job');
            $table->text('schedule');
            $table->timestampTz('run_at', 6)->nullable();
            $table->text('parameters');
            $table->text('scheduled_by_person')->nullable();
            $table->timestampsTz(6);

            $table->index('job');
        });
    }
};
