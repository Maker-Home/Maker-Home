<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Support\Refusal;

/**
 * The core's taker of payment reports, for a test (docs/design.md section 8.2): it keeps every report it
 * is handed, in order, a repeat included, so a test reads what a provider handed over.
 */
final class RecordingPaymentReports implements PaymentReports
{
    /** @var list<PaymentReport> Every report it was handed, in order. */
    public array $reports = [];

    /**
     * Keep a report.
     *
     * @param  PaymentReport  $report  The report.
     */
    #[\Override]
    public function record(PaymentReport $report): true|Refusal
    {
        $this->reports[] = $report;

        return true;
    }
}
