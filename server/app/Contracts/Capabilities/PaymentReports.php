<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * Where what a payment provider's incoming calls report is taken (docs/design.md section 8.2, INT-16,
 * SEC-26): a charge settled, a refund, a dispute, a saved method changed. The core implements it and
 * decides what each means; the provider only translates, and answers its reports in what processing a
 * call answers ({@see ProcessedCall}). No provider is handed this: the worker that processed a proven
 * call gives each report to it with the provider whose call it was, after the provider's guarded call
 * has returned and before the call is marked processed, so a report is only ever of the provider that
 * proved it, about that provider's own charges, disputes and methods.
 *
 * A report that matches no charge yet is kept by the core and taken, never refused, since a refused call
 * holds every later call about its record.
 */
interface PaymentReports
{
    /**
     * Take one report. Taking the same report twice has no further effect.
     *
     * @param  InstalledProvider  $provider  The provider whose proven call carried it.
     * @param  PaymentReport  $report  The report.
     * @return true|Refusal A refusal with code `unavailable` when the core cannot take it now; the call then
     *                      holds its record until it is replayed.
     */
    public function record(InstalledProvider $provider, PaymentReport $report): true|Refusal;
}
