<?php

/*
 * An announcement is answered with the persistent places it was posted to (docs/design.md MSG-12), so the
 * answers kept for a repeat of posting one, which hold the shape of before, are forgotten. Posting is the
 * one write of an announcement that keeps its answer.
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
