<?php

/*
 * The printed codes people carry (docs/design.md ACC-4, SEC-10, LOG-3, D195).
 *
 * A printed code is a long random value an admin made for one person, shown once and never kept: the row
 * holds the SHA-256 of the whole text and nothing else of it, under a unique index, so the one read that
 * finds whose a scanned text is reads that index alone. Beside it are the person it is for, the label the
 * admin typed and, once it is revoked, the moment it was. A person may hold several, and a revoked code
 * is never brought back. Who made and revoked each is the audit trail's.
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
        Schema::create('printed_codes', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->text('label');
            $table->text('fingerprint')->unique();
            $table->timestampTz('revoked_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index(['person_id', 'id']);
        });
        DB::statement("ALTER TABLE printed_codes ADD CONSTRAINT printed_codes_fingerprint_shape CHECK (fingerprint ~ '^[0-9a-f]{64}$')");
        DB::statement('ALTER TABLE printed_codes ADD CONSTRAINT printed_codes_label_length CHECK (char_length(label) BETWEEN 1 AND 100)');
        DB::statement('ALTER TABLE printed_codes ADD CONSTRAINT printed_codes_revoked_after_made CHECK (revoked_at IS NULL OR revoked_at >= created_at)');
    }
};
