<?php

/*
 * The webhook queue keeps how the sender of an unproven call has been asked about it (docs/design.md
 * OPS-13, PAY-54, PAY-55, SEC-20): ask_tries counts the tries that could not reach its sender, apart from
 * attempts, so a replay starts its delays again while attempts stays the total; asked_at is when it was
 * last asked, so a try is spent only once its delay has passed; started_by names the run of the job that
 * last began a call, so a job that fails for good settles only a call it began; and counted says the call
 * was counted against its address as it was stored, so the count is taken back once it is proven. Rows
 * stored before have no try, no moment, no job and no count.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the columns.
     */
    public function up(): void
    {
        Schema::table('incoming_webhooks', function (Blueprint $table): void {
            $table->integer('ask_tries')->default(0);
            $table->timestampTz('asked_at', 6)->nullable();
            $table->text('started_by')->nullable();
            $table->boolean('counted')->default(false);
        });
    }
};
