<?php

/*
 * The integration keys part (docs/design.md API-22, INT-14, D38): a key carries what the thing behind it
 * is told to show while it waits, as an admin types it. integration_keys gains screen_layout, the name of
 * a layout, and screen_values, its named values as a list of name and value in the order the admin gave
 * them, kept as the key's permissions are kept: a small list in one column. Both are null while nothing
 * is set, so every key on file stays as it is. No default (R51).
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
        Schema::table('integration_keys', function (Blueprint $table): void {
            $table->text('screen_layout')->nullable();
            $table->jsonb('screen_values')->nullable();
        });
    }
};
