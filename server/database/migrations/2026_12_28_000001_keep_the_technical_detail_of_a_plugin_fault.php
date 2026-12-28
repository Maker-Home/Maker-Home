<?php

/*
 * The throw behind a plugin fault is kept as `plugin_faults.detail`, a nullable text, with addresses
 * stripped of their query string and secrets masked (INT-11, LOG-3). A fault recorded before has none.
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
        Schema::table('plugin_faults', function (Blueprint $table): void {
            $table->text('detail')->nullable();
        });
    }
};
