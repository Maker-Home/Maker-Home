<?php

declare(strict_types=1);

namespace App\Support\Recovery;

use App\Enums\Recovery\RecoveryCaseStanding;
use App\Enums\Recovery\RecoveryFixStep;
use App\Models\Recovery\RecoveryCase;
use App\Services\Recovery\Reports\RecoveryReportCases;
use Carbon\CarbonImmutable;

/**
 * One case of a failed payment as the reports of failed payments read it at a moment (docs/design.md
 * PAY-31, REP-1, REP-2), by {@see RecoveryReportCases}: where it stood then, what it owed when it opened
 * and then, when it was paid, what it owed when it ended unpaid, and the step that led to the payment.
 * Worked out each time from the ledger and the case's records, and never stored.
 */
final readonly class RecoveryReportCase
{
    /**
     * @param  RecoveryCase  $case  The case.
     * @param  RecoveryCaseDetails  $details  What where it stood was worked out from, at the moment.
     * @param  RecoveryCaseStanding  $standing  Where it stood at the moment.
     * @param  int  $failed  What its lines owed when it opened, in minor units.
     * @param  ?CarbonImmutable  $recoveredAt  When its last line came to owe nothing, for a case recovered by the moment; null otherwise.
     * @param  int  $lost  What its lines still owed when it ended, for a case ended by the moment; 0 otherwise.
     * @param  ?RecoveryFixStep  $step  The step that led to its payment, for a case recovered by the moment; null otherwise.
     */
    public function __construct(
        public RecoveryCase $case,
        public RecoveryCaseDetails $details,
        public RecoveryCaseStanding $standing,
        public int $failed,
        public ?CarbonImmutable $recoveredAt,
        public int $lost,
        public ?RecoveryFixStep $step,
    ) {}
}
