<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * The core's taker of payment reports, for a test (`docs/requirements/payments.md`): it keeps every report it
 * is handed, in order, a repeat included, so a test reads what a plugin handed over.
 */
final class RecordingPaymentReports implements PaymentReports
{
    /** @var list<PaymentReport> Every report it was handed, in order. */
    public array $reports = [];

    /** @var list<string> The name of the plugin each report came from, in the same order. */
    public array $plugins = [];

    /**
     * Keep a report.
     *
     * @param  InstalledPlugin  $plugin  The plugin whose call carried it.
     * @param  PaymentReport  $report  The report.
     */
    #[\Override]
    public function record(InstalledPlugin $plugin, PaymentReport $report): true|Refusal
    {
        $this->reports[] = $report;
        $this->plugins[] = $plugin->name();

        return true;
    }
}
