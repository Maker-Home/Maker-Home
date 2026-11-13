<?php

/*
 * A sign-in session records when the sample admin of a developer's machine signed in with the sample
 * password (docs/design.md OPS-37, D192): the one way there for a role's powers to be live with no second
 * factor, recorded under its own name so that no session says an authenticator code or a passkey was
 * proven when none was. The column is open, as every factor's is, and no stored session has one.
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
        Schema::table('sign_in_sessions', function (Blueprint $table): void {
            $table->timestampTz('development_sign_in_proven_at', 6)->nullable();
        });
    }
};
