<?php

/*
 * The integration keys part (docs/design.md R576, D240): a key can be put in a demonstration.
 * integration_keys gains demonstration_name, the name of what the thing behind the key plays by itself,
 * and demonstration_ends_at, the moment it ends by itself. Both are null while the key is in none, and
 * the database holds that they are set or cleared together. A demonstration past its end is none: that
 * is read from the end and the clock, so nothing clears the columns when it ends. No default (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the columns, and the check that they go together.
     */
    public function up(): void
    {
        Schema::table('integration_keys', function (Blueprint $table): void {
            $table->text('demonstration_name')->nullable();
            $table->timestampTz('demonstration_ends_at', 6)->nullable();
        });
        DB::statement('ALTER TABLE integration_keys ADD CONSTRAINT integration_keys_demonstration_whole CHECK ((demonstration_name IS NULL) = (demonstration_ends_at IS NULL))');
    }
};
