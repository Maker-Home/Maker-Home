<?php

/*
 * A paid span is never changed once recorded (docs/design.md MEM-6, MIG-3, MIG-25). When the day a span
 * is paid through turns out earlier than recorded, the import from the system being left (and, later, a
 * refund) records a correction: a row of its own that names the span it corrects, the day that span now
 * ends and what wrote it. Standing reads a span by its latest correction, so the span's own row and every
 * earlier correction stay as they were written.
 *
 * Like every record table it has no default but its key and public id, and its reference acts on nothing.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of corrections.
     */
    public function up(): void
    {
        Schema::create('membership_period_corrections', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('membership_period_id')->constrained('membership_periods');
            $table->date('paid_through');
            $table->text('recorded_by');
            $table->timestampsTz(6);

            $table->index('membership_period_id');
        });
        DB::statement("ALTER TABLE membership_period_corrections ADD CONSTRAINT membership_period_corrections_source_known CHECK (recorded_by IN ('payment', 'import', 'assignment'))");
    }
};
