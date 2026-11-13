<?php

/*
 * The sign-in pages' tables (docs/design.md SEC-20, SEC-32, MEM-21, SEC-59, OPS-31).
 *
 * Records, audited, with a public id, no column default and no foreign key that acts by itself (R51):
 * `passwords`, a person's one password as the hasher keeps it; and `sign_in_links`, each link the
 * pages emailed or the command line printed, kept by the fingerprint of its secret and never the secret,
 * with its kind, its end, when it was used, and what it is for: the fresh proof it gives, or the new
 * sign-in address it confirms with the ID check or the sign-in session that asked for the change.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the tables.
     */
    public function up(): void
    {
        Schema::create('passwords', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->unique()->constrained('people');
            $table->text('hash');
            $table->timestampsTz(6);
        });
        Schema::create('sign_in_links', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->text('kind');
            $table->text('fingerprint')->unique();
            $table->timestampTz('expires_at', 6);
            $table->timestampTz('used_at', 6)->nullable();
            $table->foreignId('fresh_proof_id')->nullable()->constrained('fresh_proofs');
            $table->foreignId('sign_in_address_check_id')->nullable()->constrained('sign_in_address_checks');
            $table->foreignId('sign_in_session_id')->nullable()->constrained('sign_in_sessions');
            $table->text('new_address')->nullable();
            $table->timestampsTz(6);
            $table->index(['person_id', 'kind']);
        });
    }
};
