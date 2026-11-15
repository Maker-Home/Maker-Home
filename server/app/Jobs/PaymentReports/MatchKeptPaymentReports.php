<?php

declare(strict_types=1);

namespace App\Jobs\PaymentReports;

use App\Services\PaymentReports\PaymentReportTaker;

/**
 * Every ten minutes, takes again each report a payment company sent that matched no charge when it came
 * (docs/design.md INT-16): a report that now matches is taken as it would have been, and is no longer
 * kept. It calls no plugin: a charge it matches is handed to the charge worker by its own job. The payment
 * reports part's service provider schedules it.
 */
final readonly class MatchKeptPaymentReports
{
    /**
     * Take the kept reports again.
     *
     * @param  PaymentReportTaker  $taker  Matches each and takes it.
     */
    public function handle(PaymentReportTaker $taker): void
    {
        $taker->takeKeptAgain();
    }
}
