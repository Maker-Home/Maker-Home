<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Where what a payment plugin's incoming calls report is taken (docs/design.md section 8.2, INT-16,
 * SEC-26): a charge settled, a refund, a dispute, a saved method changed. The core implements it and
 * decides what each means; the plugin only translates, and answers its reports in what processing a
 * call answers ({@see WebhookResult}). No plugin is handed this: the worker that processed a proven
 * call gives each report to it with the plugin whose call it was, after the plugin's guarded call
 * has returned and before the call is marked processed, so a report is only ever of the plugin that
 * proved it, about that payment company's own charges, disputes and methods.
 *
 * A report that matches no charge yet is kept by the core and taken, never refused, since a refused call
 * holds every later call about its record.
 */
interface PaymentReports
{
    /**
     * Take one report. Taking the same report twice has no further effect.
     *
     * @param  InstalledPlugin  $plugin  The plugin whose proven call carried it.
     * @param  PaymentReport  $report  The report.
     * @return true|Refusal A refusal with code `unavailable` when the core cannot take it now; the call then
     *                      holds its record until it is replayed.
     */
    public function record(InstalledPlugin $plugin, PaymentReport $report): true|Refusal;
}
