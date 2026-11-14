<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Refusal;

/**
 * Where a payment provider hands what it reports about the subscriptions it runs itself (docs/design.md
 * section 8.8, PAY-52, PAY-56): the core records what the provider reports and never runs such a
 * subscription. The core implements it and decides what each report means; a provider that reports takes
 * it by its constructor, where its manifest names it.
 */
interface SubscriptionReports
{
    /**
     * Take one report. Taking the same report twice has no further effect, and an older one never undoes
     * a newer.
     *
     * @param  SubscriptionReport  $report  The report.
     * @return true|Refusal A refusal with code `unavailable` when the core cannot take it now; the call then
     *                      holds its record until it is replayed.
     */
    public function record(SubscriptionReport $report): true|Refusal;
}
