<?php

/*
 * An announcement is answered with its start, its end and its website choice in place of the website tick
 * (docs/design.md MSG-12), so the answers kept for a repeat of posting one, which hold the shape of before,
 * are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['postAnnouncement'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
