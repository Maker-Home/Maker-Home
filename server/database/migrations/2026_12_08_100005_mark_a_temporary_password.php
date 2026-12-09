<?php

/*
 * A temporary password an admin set (docs/design.md SEC-69): a password keeps the moment it ends, null for a
 * password the person chose. A temporary one is kept as a hash in place of the person's password, as any is.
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
        Schema::table('passwords', function (Blueprint $table): void {
            $table->timestampTz('temporary_until', 6)->nullable();
        });
    }
};
