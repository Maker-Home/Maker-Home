<?php

/*
 * What an admin reads of an event answers its listings, `listings` (docs/design.md EVT-13, EVT-38), so the
 * answers kept for a repeat of making, publishing, canceling and repeating an event, which hold the shape
 * of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['createEvent', 'publishEvent', 'cancelEvent', 'repeatEvent'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
