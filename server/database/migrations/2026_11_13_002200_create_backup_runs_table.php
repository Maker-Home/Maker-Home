<?php

/*
 * The record of each backup and each restore test (docs/design.md OPS-3, OPS-35, OPS-36, AUD-6): a
 * working table, written only by App\Services\Backups\BackupRuns.
 *
 * A nightly run makes two rows, one for the database and one for the copy of the audit trail, which
 * share the run's batch. A row says what was backed up, its name, its size and the SHA-256 of the
 * encrypted file, the destination it went to and where that destination keeps it, when, for whom when a
 * person asked for it, and the outcome, with what went wrong or what a restore test found. A database
 * row keeps the number of rows of each table at the moment of the dump, read in the dump's own
 * snapshot, for the restore test to compare; an audit trail row keeps the place and fingerprint of the
 * copy's last entry.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table, its indexes and its checks.
     */
    public function up(): void
    {
        Schema::create('backup_runs', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->text('batch');
            $table->text('kind');
            $table->text('contents');
            $table->text('outcome');
            $table->text('name')->nullable();
            $table->bigInteger('size_bytes')->nullable();
            $table->text('sha256')->nullable();
            $table->text('destination')->nullable();
            $table->text('location')->nullable();
            $table->timestampTz('stored_at', 6)->nullable();
            $table->jsonb('table_rows')->nullable();
            $table->bigInteger('audit_last_sequence')->nullable();
            $table->text('audit_last_fingerprint')->nullable();
            $table->text('for_person_id')->nullable();
            $table->text('detail')->nullable();
            $table->timestampTz('started_at', 6);
            $table->timestampTz('finished_at', 6);

            $table->index(['kind', 'contents', 'outcome', 'finished_at']);
            $table->index('name');
        });
        DB::statement("ALTER TABLE backup_runs ADD CONSTRAINT backup_runs_kind_known CHECK (kind IN ('backup', 'restoreTest'))");
        DB::statement("ALTER TABLE backup_runs ADD CONSTRAINT backup_runs_contents_known CHECK (contents IN ('database', 'auditTrail'))");
        DB::statement("ALTER TABLE backup_runs ADD CONSTRAINT backup_runs_outcome_known CHECK (outcome IN ('succeeded', 'failed'))");
    }
};
