<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Contracts\Capabilities\WebhookResult;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentReportType;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Gives the core what a payment plugin's processed call reports (docs/design.md section 8.2, INT-16,
 * SEC-26): each report to {@see PaymentReports} or {@see SubscriptionReports}, with the plugin whose
 * proven call carried it, in the order the plugin answered them. The incoming call's worker calls it
 * after the plugin's guarded `process()` has returned and before the call is marked processed, in the
 * call's transaction, so the core's own work on a report is neither timed nor faulted as the plugin's,
 * and a report the core cannot take now leaves the call failed, holding its record, with nothing kept.
 *
 * Which reports a plugin may answer is decided once, by {@see fits()}, which the guard holds the answer
 * of `process()` to: only a payment plugin answers any, a dispute only where it declares it reports
 * disputes, and a subscription's only where it declares it reports subscriptions.
 */
final readonly class PaymentReportHandOver
{
    /**
     * @param  PaymentReports  $payments  The core's taker of payment reports.
     * @param  SubscriptionReports  $subscriptions  The core's taker of reports of subscriptions a payment company runs.
     */
    public function __construct(
        private PaymentReports $payments,
        private SubscriptionReports $subscriptions,
    ) {}

    /**
     * Whether a plugin may answer the reports a processed call carries.
     *
     * @param  InstalledPlugin  $plugin  The plugin whose call it was.
     * @param  WebhookResult  $processed  What its `process()` answered.
     */
    public static function fits(InstalledPlugin $plugin, WebhookResult $processed): bool
    {
        if ($processed->reports === []) {
            return true;
        }
        if ($plugin->manifest->capability !== Capability::PaymentInterface) {
            return false;
        }
        foreach ($processed->reports as $report) {
            $needs = $report instanceof PaymentReport
                ? ($report->type === PaymentReportType::Dispute ? PaymentAbility::ReportsDisputes : null)
                : PaymentAbility::ReportsSubscriptions;
            if ($needs !== null && ! $plugin->can($needs)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Give the core each report a processed call carries, in order, stopping at the first it cannot take.
     *
     * @param  InstalledPlugin  $plugin  The plugin whose proven call carried them.
     * @param  WebhookResult  $processed  What its `process()` answered.
     * @return true|Refusal The refusal of the report the core could not take now; the call then holds its record.
     */
    public function hand(InstalledPlugin $plugin, WebhookResult $processed): true|Refusal
    {
        foreach ($processed->reports as $report) {
            $taken = $report instanceof PaymentReport ? $this->payments->record($plugin, $report) : $this->subscriptions->record($plugin, $report);
            if ($taken instanceof Refusal) {
                return $taken;
            }
        }

        return true;
    }
}
