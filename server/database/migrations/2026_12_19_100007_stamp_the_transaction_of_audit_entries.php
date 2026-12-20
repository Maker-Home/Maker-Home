<?php

/*
 * Each audit entry names the transaction it was committed in (docs/design.md AUD-1, AUD-7): every entry of
 * one commit carries the same transaction id, so one act that changed several records is read as one. An
 * entry written before the column has none, and its fingerprint is unchanged: the column is chained only
 * where it holds a value. The index finds a transaction's entries in the trail's order.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column and its index.
     */
    public function up(): void
    {
        Schema::table('audit_entries', function (Blueprint $table): void {
            $table->text('transaction_id')->nullable();
            $table->index(['transaction_id', 'sequence']);
        });
    }
};
