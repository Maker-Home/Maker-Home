<?php

/*
 * The answers of these operations gained a field they always give (docs/design.md ADM-2, EVT-7): a
 * registration's `eventStartsAt`, when its event's first meeting starts. The answers kept for a repeat
 * of them hold the shape of before, without the field, so they are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = [
        'registerForEvent', 'registerPersonForEvent', 'cancelEventRegistration', 'reissueRegistrationPass',
    ];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
