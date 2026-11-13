<?php

/*
 * The second factor part's tables (docs/design.md SEC-2, SEC-61, D117, D170). Records, audited, with a
 * public id, no column default and no foreign key that acts by itself (R51).
 *
 * `authenticators`: one row for each authenticator app a person set up, its secret kept only encrypted
 * through the keyring. `passkeys`: one row for each passkey or security key, its public-key credential
 * as the passkeys library keeps it, named by the credential's id, with when it was last used.
 * `recovery_codes`: the codes given when a factor is set up, kept only as fingerprints, each with when it
 * was used.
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
        Schema::create('authenticators', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->text('name');
            $table->text('encrypted_secret');
            $table->timestampsTz(6);

            $table->index('person_id');
        });

        Schema::create('passkeys', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->text('name');
            $table->text('credential_id')->unique();
            $table->jsonb('credential');
            $table->timestampTz('last_used_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index('person_id');
        });

        Schema::create('recovery_codes', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->text('fingerprint')->unique();
            $table->timestampTz('used_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index('person_id');
        });
    }
};
