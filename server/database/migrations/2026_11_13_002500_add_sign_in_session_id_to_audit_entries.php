<?php

/*
 * Each audit entry names the sign-in session or personal token it was made through (docs/design.md
 * AUD-1, API-18): a person's browsers and their several personal tokens can then be told apart in the
 * trail, and after a leak one token's writes can be told from another's. The column holds the session's
 * public id, never a row key, and is empty for an entry made with no token. An entry made before it has
 * none, and its fingerprint is unchanged: the column is chained only where it holds a value.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column and its index.
     */
    public function up(): void
    {
        Schema::table('audit_entries', function (Blueprint $table): void {
            $table->text('sign_in_session_id')->nullable();
            $table->index(['sign_in_session_id', 'sequence']);
        });
    }
};
