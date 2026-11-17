<?php

/*
 * Which moment of which period of a certification was announced to its holder (docs/design.md CERT-8):
 * `certification_announcements`, a working table, so the daily job that announces renewal opening, the
 * end coming soon and the end passed announces each once however often it runs.
 *
 * A claim names the grant that gave the period, the moment, and the period's last day. A renewal is a new
 * grant, so its period has moments of its own; a change of the validity period gives the period another
 * last day, and so moments of its own too. Where a holding stands is never read from here (P6).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of claims.
     */
    public function up(): void
    {
        Schema::create('certification_announcements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('certification_grant_id')->constrained('certification_grants');
            $table->text('moment');
            $table->date('valid_until');
            $table->timestampTz('announced_at', 6);

            $table->unique(['certification_grant_id', 'moment', 'valid_until']);
        });
    }
};
