<?php

/*
 * An authenticator app's record says when a code of it was last accepted at a check (docs/design.md
 * SEC-2, POR-16), as a passkey's says when it last answered a challenge. Null until the first.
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
        Schema::table('authenticators', function (Blueprint $table): void {
            $table->timestampTz('last_used_at', 6)->nullable();
        });
    }
};
