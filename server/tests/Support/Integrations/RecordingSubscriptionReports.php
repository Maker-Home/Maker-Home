<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * The core's taker of reports about subscriptions a provider runs itself, for a test (docs/design.md
 * section 8.8): it keeps every report it is handed, in order, a repeat included.
 */
final class RecordingSubscriptionReports implements SubscriptionReports
{
    /** @var list<SubscriptionReport> Every report it was handed, in order. */
    public array $reports = [];

    /** @var list<string> The name of the provider each report came from, in the same order. */
    public array $providers = [];

    /**
     * Keep a report.
     *
     * @param  InstalledProvider  $provider  The provider whose call carried it.
     * @param  SubscriptionReport  $report  The report.
     */
    #[\Override]
    public function record(InstalledProvider $provider, SubscriptionReport $report): true|Refusal
    {
        $this->reports[] = $report;
        $this->providers[] = $provider->name();

        return true;
    }
}
