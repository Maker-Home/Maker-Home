<?php

/*
 * The webhook queue keeps the address each call came from, as a limit counts it (docs/design.md SEC-26,
 * SEC-28, PAY-54): a call that its job refuses, when its sender was asked back or when its provider cannot
 * ask, is then counted as a refused credential against that address, as a call refused at the door is.
 * Rows stored before have none, and are counted against nothing.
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
        Schema::table('incoming_webhooks', function (Blueprint $table): void {
            $table->text('caller_address')->nullable();
        });
    }
};
