<?php

/*
 * A tool answers whether it is in use, how its sessions run and for how long, `inUse`, `sessionMode` and
 * `sessionSeconds`, and a piece of hardware the open tool session its key opened, `session` (docs/design.md
 * ACC-9, HW-7), so the answers kept for a repeat of making a tool, of adding hardware and of making an
 * area, whose answer holds the hardware located at it, which hold the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['createTool', 'addHardware', 'createArea'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
