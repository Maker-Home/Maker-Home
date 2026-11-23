<?php

/*
 * The four agreement reports take new keys, so none is named for one agreement (docs/design.md AGR-9, REP-4):
 * waiverStatus becomes agreementStatus, waiverSignatures agreementSignatures, waiversRunningOut
 * agreementSignaturesExpiring and waiverUnsignedForEvents agreementsUnsignedForEvents. What is kept under an
 * old key, a saved view, a schedule, a run or an export, names a report that is no longer there, and is
 * deleted.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The old keys. */
    private const array KEYS = ['waiverStatus', 'waiverSignatures', 'waiversRunningOut', 'waiverUnsignedForEvents'];

    /** The tables that keep a report's key. */
    private const array TABLES = ['report_schedules', 'saved_views', 'exports', 'report_runs'];

    /**
     * Delete what each table keeps under an old key.
     */
    public function up(): void
    {
        foreach (self::TABLES as $table) {
            DB::table($table)->whereIn('report_key', self::KEYS)->delete();
        }
    }
};
