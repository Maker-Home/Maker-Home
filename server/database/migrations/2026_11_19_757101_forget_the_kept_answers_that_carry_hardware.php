<?php

/*
 * Hardware is answered with the moment the door it is located at stops being kept unlocked by itself for
 * an event (docs/design.md EVT-39, HW-7), so the answers kept for a repeat of an operation that answers
 * hardware, which hold the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['addHardware'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
