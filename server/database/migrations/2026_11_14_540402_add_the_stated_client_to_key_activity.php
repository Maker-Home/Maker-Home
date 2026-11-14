<?php

/*
 * The integration keys part (docs/design.md INT-14, API-22): what a key last said of itself, the first
 * product of its User-Agent, is kept beside the stamp of its last call. key_activity gains client_name
 * and client_version, written in the statement that writes last_called_at, at most once a minute and
 * with no audit entry, as the rest of the row is: working state, not a fact of the key's record. Each is
 * null where the key stated nothing that fits, and the version also where it stated a name alone. It is
 * text a stranger chose, kept as text and read by nothing that decides.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the columns.
     */
    public function up(): void
    {
        Schema::table('key_activity', function (Blueprint $table): void {
            $table->text('client_name')->nullable();
            $table->text('client_version')->nullable();
        });
    }
};
