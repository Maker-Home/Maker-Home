<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * Where a payment provider hands what it reports about the subscriptions it runs itself (docs/design.md
 * section 8.8, PAY-52, PAY-56): the core records what the provider reports and never runs such a
 * subscription. The core implements it and decides what each report means. As with {@see PaymentReports},
 * no provider is handed this: a provider answers its reports in what processing a call answers, and the
 * worker gives each to it with the provider whose proven call it was.
 */
interface SubscriptionReports
{
    /**
     * Take one report. Taking the same report twice has no further effect, and an older one never undoes
     * a newer.
     *
     * @param  InstalledProvider  $provider  The provider whose proven call carried it.
     * @param  SubscriptionReport  $report  The report.
     * @return true|Refusal A refusal with code `unavailable` when the core cannot take it now; the call then
     *                      holds its record until it is replayed.
     */
    public function record(InstalledProvider $provider, SubscriptionReport $report): true|Refusal;
}
