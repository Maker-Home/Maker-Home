<?php

/*
 * The integration keys part (docs/design.md API-22, SEC-60): a key may be limited to the networks it is
 * used from. integration_keys gains allowed_networks, the building's network by reference and ranges of
 * the key's own, null for a key used from anywhere. No default and no conversion of rows.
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
        Schema::table('integration_keys', function (Blueprint $table): void {
            $table->jsonb('allowed_networks')->nullable();
        });
    }
};
