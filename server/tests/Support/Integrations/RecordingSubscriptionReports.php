<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * The core's taker of reports about subscriptions a payment company runs itself, for a test
 * (`docs/requirements/payments.md`): it keeps every report it is handed, in order, a repeat included.
 */
final class RecordingSubscriptionReports implements SubscriptionReports
{
    /** @var list<SubscriptionReport> Every report it was handed, in order. */
    public array $reports = [];

    /** @var list<string> The name of the plugin each report came from, in the same order. */
    public array $plugins = [];

    /**
     * Keep a report.
     *
     * @param  InstalledPlugin  $plugin  The plugin whose call carried it.
     * @param  SubscriptionReport  $report  The report.
     */
    #[\Override]
    public function record(InstalledPlugin $plugin, SubscriptionReport $report): true|Refusal
    {
        $this->reports[] = $report;
        $this->plugins[] = $plugin->name();

        return true;
    }
}
