<?php

/*
 * A queue item's assignee, and a person's resolution of an item of the two queues that count repeats
 * (docs/design.md QUE-2, LOG-5, SEC-28).
 *
 * queue_item_takes becomes queue_item_assignments, a record: who an item is assigned to, one row an item
 * at most, kept by the queue, the type of record and the record's reference, which on a queue that counts
 * repeats is the fingerprint its occurrences share. taken_at becomes assigned_at. An assignment has no
 * time after which it lapses, so the setting that gave one, queueTakeSeconds, is removed.
 *
 * queue_item_resolutions, a record kept as it was written: who resolved an item of the system faults or
 * the security events queue, a person or an integration key, at most one of the two, and when, keyed by
 * the queue, the type of record and the fingerprint. The queue works out from it whether an item is in it;
 * nothing else changes.
 *
 * log_entries.fingerprint: the fingerprint of an error line, worked out when the line is written and
 * kept beside it, indexed with the line's id so that the queue groups the lines of one fingerprint and the
 * log lists them. Lines written before have none. No column has a default and no foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Rename the takes, add the resolutions and the log's fingerprint, and remove the take's setting.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE queue_item_takes RENAME TO queue_item_assignments');
        DB::statement('ALTER TABLE queue_item_assignments RENAME COLUMN taken_at TO assigned_at');
        DB::statement('ALTER SEQUENCE queue_item_takes_id_seq RENAME TO queue_item_assignments_id_seq');
        DB::statement('ALTER INDEX queue_item_takes_pkey RENAME TO queue_item_assignments_pkey');
        DB::statement('ALTER INDEX queue_item_takes_public_id_unique RENAME TO queue_item_assignments_public_id_unique');
        DB::statement('ALTER INDEX queue_item_takes_queue_key_record_type_record_reference_unique RENAME TO queue_item_assignments_queue_key_record_type_record_reference_unique');
        DB::statement('ALTER INDEX queue_item_takes_person_id_index RENAME TO queue_item_assignments_person_id_index');
        DB::statement('ALTER TABLE queue_item_assignments RENAME CONSTRAINT queue_item_takes_person_id_foreign TO queue_item_assignments_person_id_foreign');

        Schema::create('queue_item_resolutions', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('queue_key');
            $table->text('record_type');
            $table->text('record_reference');
            $table->foreignId('resolved_by_person_id')->nullable()->constrained('people');
            $table->foreignId('resolved_by_integration_key_id')->nullable()->constrained('integration_keys');
            $table->timestampTz('resolved_at', 6);
            $table->timestampsTz(6);

            $table->index(['queue_key', 'record_type', 'record_reference', 'resolved_at']);
            $table->index('resolved_by_person_id');
            $table->index('resolved_by_integration_key_id');
        });
        DB::statement('ALTER TABLE queue_item_resolutions ADD CONSTRAINT queue_item_resolutions_one_actor CHECK (resolved_by_person_id IS NULL OR resolved_by_integration_key_id IS NULL)');

        Schema::table('log_entries', function (Blueprint $table): void {
            $table->text('fingerprint')->nullable();
            $table->index(['fingerprint', 'id']);
        });

        DB::table('settings')->where('name', 'queueTakeSeconds')->delete();
    }
};
