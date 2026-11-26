<?php

/*
 * Indexes for the filters the access record offers (docs/design.md API-5, ACC-13): by tool, by area, by
 * action, by whether a check was allowed, by the reason it was refused, and by whether agreements were not
 * asked. Each ends in the record's order, newest first by the moment a check was answered for and then by
 * its row, so a page and its count read the newest entries straight from the index. The record only grows.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the six indexes.
     */
    public function up(): void
    {
        Schema::table('access_records', function (Blueprint $table): void {
            $table->index(['tool_id', 'checked_at', 'id']);
            $table->index(['area_id', 'checked_at', 'id']);
            $table->index(['action', 'checked_at', 'id']);
            $table->index(['allowed', 'checked_at', 'id']);
            $table->index(['reason', 'checked_at', 'id']);
            $table->index(['agreements_not_asked', 'checked_at', 'id']);
        });
    }
};
