<?php

/*
 * A piece of hardware reports what is wrong with each of its parts (docs/design.md HW-15, R520):
 * `hardware_health`, a working table, holds the last report of each piece, its faults and when it came, and
 * one report replaces the one before whole. A piece that never reported has no row. No foreign key acts
 * (R51): a piece is retired, never deleted.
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
        Schema::create('hardware_health', function (Blueprint $table): void {
            $table->foreignId('hardware_id')->primary()->constrained('hardware');
            $table->json('faults');
            $table->timestampTz('reported_at', 6);
        });
    }
};
