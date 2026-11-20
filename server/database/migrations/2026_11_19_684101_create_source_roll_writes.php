<?php

/*
 * What the hourly write of the import source's roll did for each person (docs/design.md MIG-42, QUE-2):
 * `source_roll_writes`, a working table, so the queue Out of step with the source shows, on each item,
 * what was written for its person, what would have been while writing is off, what the source refused,
 * and why one was left for a person. A row is written once for one state of a person, never every hour.
 * It holds no address and no name, and what the source should show is never read from here (P6).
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
        Schema::create('source_roll_writes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('plugin_id')->constrained('plugins');
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('membership_id')->constrained('memberships');
            $table->text('wanted');
            $table->date('paid_through')->nullable();
            $table->text('outcome');
            $table->text('detail')->nullable();
            $table->timestampTz('recorded_at', 6);
            $table->index(['person_id', 'id']);
        });
    }
};
