<?php

/*
 * The security events (docs/design.md SEC-28, AUD-1): refusals counted as they happen, over a limit, a
 * bad credential, a blocked address. A working table, written only by
 * App\Services\RateLimits\SecurityEvents. One row counts one subject's refusals of one kind within one
 * window: for a limit the wait the limiter gave, otherwise the hour. The window's end is fixed for the
 * whole window, so every refusal in it lands on the one row, which the unique index makes certain. Rows
 * are purged by age, a setting.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table and its indexes.
     */
    public function up(): void
    {
        Schema::create('security_events', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->text('kind');
            $table->text('rate_limit_class')->nullable();
            $table->text('counted_by')->nullable();
            $table->text('subject');
            $table->integer('count');
            $table->timestampTz('first_at', 6);
            $table->timestampTz('last_at', 6);
            $table->timestampTz('window_ends_at');

            $table->index(['kind', 'window_ends_at']);
            $table->index('last_at');
        });
        DB::statement('CREATE UNIQUE INDEX security_events_one_row_a_window ON security_events (kind, rate_limit_class, counted_by, subject, window_ends_at) NULLS NOT DISTINCT');
        DB::statement('ALTER TABLE security_events ADD CONSTRAINT security_events_count_positive CHECK (count > 0)');
    }
};
