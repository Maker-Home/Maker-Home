<?php

/*
 * Indexes for two filters the audit trail offers (docs/design.md API-5, AUD-1): by the type of an entry,
 * which the views of sign-ins, security alerts and sensitive details viewed use, and by the operation that
 * made it. Each ends in the trail's order, newest first by its place in the chain, so a page and its count
 * read the newest entries straight from the index. The filter by a personal token has its index already,
 * on the sign-in session and the place in the chain.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the two indexes.
     */
    public function up(): void
    {
        Schema::table('audit_entries', function (Blueprint $table): void {
            $table->index(['type', 'sequence']);
            $table->index(['operation_id', 'sequence']);
        });
    }
};
