<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Refusal;

/**
 * Where a payment provider hands what its incoming calls report (docs/design.md section 8.2, INT-16): a
 * charge settled, a refund, a dispute, a saved method changed. The core implements it and decides what
 * each means; the provider only translates. A provider that reports takes it by its constructor, where
 * its manifest names it.
 *
 * A report that matches no charge yet is kept by the core and taken, never refused, since a refused call
 * holds every later call about its record.
 */
interface PaymentReports
{
    /**
     * Take one report. Taking the same report twice has no further effect.
     *
     * @param  PaymentReport  $report  The report.
     * @return true|Refusal A refusal with code `unavailable` when the core cannot take it now; the call then
     *                      holds its record until it is replayed.
     */
    public function record(PaymentReport $report): true|Refusal;
}
