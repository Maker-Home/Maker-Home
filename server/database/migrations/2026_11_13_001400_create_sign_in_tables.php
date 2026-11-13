<?php

/*
 * The sign-in part's tables (docs/design.md API-14, API-15, API-18, SEC-21, SEC-59, D167).
 *
 * Records, audited, with a public id, no column default and no foreign key that acts by itself (R51):
 * `oauth_clients`, the registered clients, whose key is the public id itself, because Passport finds a
 * client by its key and the client's id is what a client sends as `client_id`; `sign_in_sessions`, one
 * row for each browser signed in and one for each personal token; `fresh_proofs`, each proof asked
 * for, with when it was given.
 *
 * Working tables, written without entries (D154): Passport's three, `oauth_auth_codes`,
 * `oauth_access_tokens` and `oauth_refresh_tokens`, which it writes and revokes by its own queries and
 * which name the sign-in session by its public id and the client by its; `sign_in_session_uses`, when
 * each session was last used, a stamp written on every call, kept off the record so a call writes no
 * entry; and `fresh_proof_uses`, the claim that a proof given for one call has been used, written
 * inside that call's transaction. The stamp also keeps when a role's powers last lapsed for want of use,
 * which only a second factor proven later undoes (SEC-21). Passport's device codes are not made: that grant is off.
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
        Schema::create('oauth_clients', function (Blueprint $table): void {
            $table->text('public_id')->primary();
            $table->text('name');
            $table->text('secret');
            $table->text('provider')->nullable();
            $table->text('redirect_uris');
            $table->text('grant_types');
            $table->boolean('revoked');
            $table->timestampsTz(6);
        });

        Schema::create('sign_in_sessions', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->text('kind');
            $table->text('name')->nullable();
            $table->text('device');
            $table->text('made_from_address');
            $table->timestampTz('password_proven_at', 6)->nullable();
            $table->timestampTz('emailed_link_proven_at', 6)->nullable();
            $table->timestampTz('authenticator_code_proven_at', 6)->nullable();
            $table->timestampTz('passkey_proven_at', 6)->nullable();
            $table->timestampTz('expires_at', 6)->nullable();
            $table->timestampTz('ended_at', 6)->nullable();
            $table->text('end_reason')->nullable();
            $table->timestampsTz(6);

            $table->index(['person_id', 'kind']);
        });

        Schema::create('sign_in_session_uses', function (Blueprint $table): void {
            $table->foreignId('sign_in_session_id')->primary()->constrained('sign_in_sessions');
            $table->timestampTz('last_used_at', 6);
            $table->timestampTz('powers_lapsed_at', 6)->nullable();
        });

        Schema::create('fresh_proofs', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('sign_in_session_id')->constrained('sign_in_sessions');
            $table->text('operation');
            $table->text('record_ids');
            $table->text('return_address');
            $table->text('state');
            $table->timestampTz('expires_at', 6);
            $table->timestampTz('given_at', 6)->nullable();
            $table->text('given_with')->nullable();
            $table->timestampsTz(6);

            $table->index(['sign_in_session_id', 'given_at']);
        });

        Schema::create('fresh_proof_uses', function (Blueprint $table): void {
            $table->foreignId('fresh_proof_id')->primary()->constrained('fresh_proofs');
            $table->timestampTz('used_at', 6);
        });

        Schema::create('oauth_auth_codes', function (Blueprint $table): void {
            $table->char('id', 80)->primary();
            $table->text('user_id')->index();
            $table->text('client_id');
            $table->text('scopes')->nullable();
            $table->boolean('revoked');
            $table->timestampTz('expires_at')->nullable();
        });

        Schema::create('oauth_access_tokens', function (Blueprint $table): void {
            $table->char('id', 80)->primary();
            $table->text('user_id')->nullable()->index();
            $table->text('client_id');
            $table->text('name')->nullable();
            $table->text('scopes')->nullable();
            $table->boolean('revoked');
            $table->timestampsTz();
            $table->timestampTz('expires_at')->nullable();
        });

        Schema::create('oauth_refresh_tokens', function (Blueprint $table): void {
            $table->char('id', 80)->primary();
            $table->char('access_token_id', 80)->index();
            $table->boolean('revoked');
            $table->timestampTz('expires_at')->nullable();
        });
    }
};
