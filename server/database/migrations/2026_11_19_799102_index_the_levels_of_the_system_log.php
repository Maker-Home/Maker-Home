<?php

/*
 * An index for the system log's filter by level (docs/design.md API-5): it ends in the log's order, newest
 * line first by its row, so a page kept to one level reads its newest lines straight from the index.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the index.
     */
    public function up(): void
    {
        Schema::table('log_entries', function (Blueprint $table): void {
            $table->index(['level', 'id']);
        });
    }
};
