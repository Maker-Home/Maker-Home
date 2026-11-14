<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentProviderAbility;
use App\Enums\Integrations\PaymentReportKind;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * Gives the core what a payment provider's processed call reports (docs/design.md section 8.2, INT-16,
 * SEC-26): each report to {@see PaymentReports} or {@see SubscriptionReports}, with the provider whose
 * proven call carried it, in the order the provider answered them. The incoming call's worker calls it
 * after the provider's guarded `process()` has returned and before the call is marked processed, in the
 * call's transaction, so the core's own work on a report is neither timed nor faulted as the provider's,
 * and a report the core cannot take now leaves the call failed, holding its record, with nothing kept.
 *
 * Which reports a provider may answer is decided once, by {@see fits()}, which the guard holds the answer
 * of `process()` to: only a payment provider answers any, a dispute only where it declares it reports
 * disputes, and a subscription's only where it declares it reports subscriptions.
 */
final readonly class PaymentReportHandOver
{
    /**
     * @param  PaymentReports  $payments  The core's taker of payment reports.
     * @param  SubscriptionReports  $subscriptions  The core's taker of reports of subscriptions a provider runs.
     */
    public function __construct(
        private PaymentReports $payments,
        private SubscriptionReports $subscriptions,
    ) {}

    /**
     * Whether a provider may answer the reports a processed call carries.
     *
     * @param  InstalledProvider  $provider  The provider whose call it was.
     * @param  ProcessedCall  $processed  What its `process()` answered.
     */
    public static function fits(InstalledProvider $provider, ProcessedCall $processed): bool
    {
        if ($processed->reports === []) {
            return true;
        }
        if ($provider->manifest->capability !== Capability::PaymentProvider) {
            return false;
        }
        foreach ($processed->reports as $report) {
            $needs = $report instanceof PaymentReport
                ? ($report->kind === PaymentReportKind::Dispute ? PaymentProviderAbility::ReportsDisputes : null)
                : PaymentProviderAbility::ReportsSubscriptions;
            if ($needs !== null && ! $provider->can($needs)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Give the core each report a processed call carries, in order, stopping at the first it cannot take.
     *
     * @param  InstalledProvider  $provider  The provider whose proven call carried them.
     * @param  ProcessedCall  $processed  What its `process()` answered.
     * @return true|Refusal The refusal of the report the core could not take now; the call then holds its record.
     */
    public function hand(InstalledProvider $provider, ProcessedCall $processed): true|Refusal
    {
        foreach ($processed->reports as $report) {
            $taken = $report instanceof PaymentReport ? $this->payments->record($provider, $report) : $this->subscriptions->record($provider, $report);
            if ($taken instanceof Refusal) {
                return $taken;
            }
        }

        return true;
    }
}
