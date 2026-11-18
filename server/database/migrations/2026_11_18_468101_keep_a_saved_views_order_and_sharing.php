<?php

/*
 * A saved view's order and whether it is shared (docs/design.md REP-3, REP-5).
 *
 * A saved view holds the order of its report's list, null for the list's own, and whether its maker
 * shares it with everyone who may open its list. Every view on file is shared, as a new one is to start
 * with; the column then keeps no default, as a record's columns keep none (R51).
 *
 * A run keeps the order it was asked in, and a schedule the order it copied from its view with the view's
 * parameters, so a schedule sends the order that was confirmed when it was made. Each is null for the
 * list's own order.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the order to views, runs and schedules, and sharing to views.
     */
    public function up(): void
    {
        Schema::table('saved_views', function (Blueprint $table): void {
            $table->text('sort')->nullable();
            $table->boolean('shared')->default(true);
        });
        DB::statement('ALTER TABLE saved_views ALTER COLUMN shared DROP DEFAULT');
        Schema::table('report_runs', function (Blueprint $table): void {
            $table->text('sort')->nullable();
        });
        Schema::table('report_schedules', function (Blueprint $table): void {
            $table->text('sort')->nullable();
        });
    }
};
