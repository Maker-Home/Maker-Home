<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Contracts\Seams\SeamDefault;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * The stand-in for the core's taker of reports about subscriptions a payment company runs itself, until the part
 * that takes them binds its own (docs/design.md section 8.8): it takes none, so a plugin's incoming call
 * that carries one fails and holds its record on the webhook queue, to be replayed once reports are taken.
 * It carries the mark of a seam's default, so `mh seams waiting` names it while it serves.
 */
final readonly class RefusingSubscriptionReports implements SeamDefault, SubscriptionReports
{
    /**
     * Take none.
     *
     * @param  InstalledPlugin  $plugin  The plugin whose call carried it.
     * @param  SubscriptionReport  $report  The report.
     */
    #[\Override]
    public function record(InstalledPlugin $plugin, SubscriptionReport $report): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, 'Subscription reports cannot be accepted yet.', 'Nothing takes reports of subscriptions a payment company runs in this server yet.');
    }
}
