<?php

/*
 * A check-in's answer gained a field it always gives (docs/design.md AGR-8, EVT-9): `waiverSigners`, the
 * parts the waiver takes for the person. The answers kept for a repeat of checking in hold the shape of
 * before, without the field, so they are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['checkInRegistration'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
