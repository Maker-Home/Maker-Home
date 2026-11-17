<?php

/*
 * The class passes (docs/design.md EVT-33, EVT-35, SEC-36, D303): the fixed code in the confirmation of a
 * registration priced as a nonmember's.
 *
 * A pass is a long random value made in the worker that sends the message it goes in, and never kept: the
 * row holds the SHA-256 of the whole text and nothing else of it, under a unique index, so the one read that
 * finds whose a scanned text is reads that index alone. Beside it are the registration it is for, the moment
 * it was issued and, once a new pass was sent in its place, the moment it was replaced. A registration may
 * hold several working passes, since a send tried again makes one more and a pass that was delivered keeps
 * working, and a replaced pass is never brought back. Whether a pass lets anyone in is worked out from its
 * registration and its event at the moment it is shown, and nothing of it is stored here. Who issued and
 * replaced each is the audit trail's.
 *
 * Like every record table, it has no default but its key and public id, and its reference acts on
 * nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table and the checks that hold its rules.
     */
    public function up(): void
    {
        Schema::create('class_passes', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('event_registration_id')->constrained('event_registrations');
            $table->text('fingerprint')->unique();
            $table->timestampTz('issued_at', 6);
            $table->timestampTz('replaced_at', 6)->nullable();
            $table->timestampTz('updated_at', 6);

            $table->index(['event_registration_id', 'id']);
        });
        DB::statement("ALTER TABLE class_passes ADD CONSTRAINT class_passes_fingerprint_shape CHECK (fingerprint ~ '^[0-9a-f]{64}$')");
        DB::statement('ALTER TABLE class_passes ADD CONSTRAINT class_passes_replaced_after_issued CHECK (replaced_at IS NULL OR replaced_at >= issued_at)');
    }
};
