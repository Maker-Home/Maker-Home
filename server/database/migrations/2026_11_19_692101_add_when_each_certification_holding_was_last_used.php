<?php

/*
 * When each holding of a certification last gave a permission that was used (docs/design.md PRM-8, D154):
 * one row a holding, beside `role_grant_uses`. It is a working table, a stamp written outside the audit
 * path, at most once an hour for a holding. A holding never used has no row. What a person may do is
 * still worked out when asked; only the moment of use, which nothing else records, is kept. Safe to run
 * again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table.
     */
    public function up(): void
    {
        if (Schema::hasTable('certification_holding_uses')) {
            return;
        }
        Schema::create('certification_holding_uses', static function (Blueprint $table): void {
            $table->foreignId('certification_holding_id')->primary()->constrained('certification_holdings');
            $table->timestampTz('last_used_at', 6);
        });
    }
};
