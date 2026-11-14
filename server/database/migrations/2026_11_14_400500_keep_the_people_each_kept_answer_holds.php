<?php

/*
 * A kept answer to an idempotency key names the people whose records it held, and the visibility classes
 * of each that it showed (docs/design.md API-4, R129, SEC-10). A repeat is answered with the kept answer
 * only while the caller may still see all of that of each person; otherwise the call is passed on, and
 * the operation answers it as it would afresh. A row kept before this column was added names nobody,
 * and is answered as it was.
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
        Schema::table('idempotency_keys', function (Blueprint $table): void {
            $table->text('answered_people')->nullable();
        });
    }
};
