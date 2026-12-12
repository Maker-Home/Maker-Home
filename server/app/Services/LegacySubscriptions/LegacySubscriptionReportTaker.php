<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\SubscriptionReportType;
use App\Models\LegacySubscriptions\LegacySubscriptionReport;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * The core's taker of what payment plugins report about the subscriptions their payment companies run
 * themselves (docs/design.md section 8.8, PAY-52, PAY-56, INT-16): the worker of an incoming call hands it
 * each report with the plugin that proved the call, inside the call's transaction. The member system never
 * runs such a subscription; it records what the company reports.
 *
 * Each report is kept once in its subscription's history, by its type, the payment, the company's status
 * and the refund it names, under a lock of the subscription, so the same report twice, or two reports of
 * one subscription at once, are kept and applied one after the other and the repeat changes nothing. A
 * report is then acted on by its type (PAY-56): a payment received is recorded against its member, or
 * held, whatever its time ({@see LegacySubscriptionPayments}), and any refund kept of it that came first is
 * recorded then; a refund or a reversal is recorded against its payment ({@see LegacySubscriptionRefunds});
 * a payment that failed or was skipped opens a case ({@see LegacySubscriptionsNotPaid}); an end marks the
 * subscription ended and lifts its hold ({@see LegacySubscriptionEnds}). Anything else is kept in the
 * history and acted on by nobody.
 */
final readonly class LegacySubscriptionReportTaker implements SubscriptionReports
{
    /** How long a report waits for another report of the same subscription, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a report is taken in. Its default connection is asked at each call.
     * @param  NamedLock  $locks  Each subscription's lock.
     * @param  LegacySubscriptionPayments  $payments  Records a payment received.
     * @param  LegacySubscriptionRefunds  $refunds  Records a refund or a reversal.
     * @param  LegacySubscriptionsNotPaid  $notPaid  Acts on a payment that failed or was skipped.
     * @param  LegacySubscriptionEnds  $ends  Acts on an end.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private LegacySubscriptionPayments $payments,
        private LegacySubscriptionRefunds $refunds,
        private LegacySubscriptionsNotPaid $notPaid,
        private LegacySubscriptionEnds $ends,
        private LoggerInterface $log,
    ) {}

    /**
     * The name of the lock a subscription's reports are taken under.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  string  $subscriptionKey  The payment company's own id for the subscription.
     */
    public static function lockOf(int $pluginKey, string $subscriptionKey): string
    {
        return 'legacySubscription.'.$pluginKey.'.'.hash('sha256', $subscriptionKey);
    }

    /**
     * Take one report: keep it once in its subscription's history, and act on it by its type. Taking the
     * same report twice has no further effect.
     *
     * @param  InstalledPlugin  $plugin  The plugin whose proven call carried it.
     * @param  SubscriptionReport  $report  The report.
     * @return true|Refusal A refusal with code `unavailable` when another report of the same subscription
     *                      held it past the wait, or its payer was merged away while it was recorded; the
     *                      call then holds its record until it is tried again.
     */
    #[\Override]
    public function record(InstalledPlugin $plugin, SubscriptionReport $report): true|Refusal
    {
        $pluginKey = $plugin->recordId;
        if ($pluginKey === null) {
            $this->log->warning('A subscription report came from a plugin with no record, and is let go', ['pluginId' => $plugin->id->value, 'type' => $report->type->value]);

            return true;
        }

        return $this->connections->connection()->transaction(function () use ($plugin, $pluginKey, $report): true|Refusal {
            if (! $this->locks->acquireForTransaction(self::lockOf($pluginKey, $report->subscriptionKey), self::LOCK_WAIT_SECONDS)) {
                return new Refusal(RefusalCode::Unavailable, 'This subscription\'s report cannot be taken now. It is tried again.', 'Another report of the same subscription held its lock past the wait.');
            }
            if ($this->kept($pluginKey, $report)) {
                return true;
            }
            $kept = $this->keep($pluginKey, $report);

            return $this->act($plugin, $report, $kept);
        });
    }

    /**
     * Act on a report just kept, by its type.
     *
     * @param  InstalledPlugin  $plugin  The plugin, with a record.
     * @param  SubscriptionReport  $report  The report.
     * @param  LegacySubscriptionReport  $kept  The report as kept.
     * @return true|Refusal A refusal with code `unavailable`, as {@see record()} gives one.
     */
    private function act(InstalledPlugin $plugin, SubscriptionReport $report, LegacySubscriptionReport $kept): true|Refusal
    {
        switch ($report->type) {
            case SubscriptionReportType::PaymentReceived:
                if ($report->amount === null || $report->amount->amount <= 0 || $report->paymentReference === null) {
                    break;
                }
                $received = $this->payments->received($plugin, $report, $kept->public_id);

                return $received instanceof Refusal ? $received : $this->refunds->afterPayment($plugin, $report->subscriptionKey, $report->paymentReference);
            case SubscriptionReportType::Refunded:
                return $this->refunds->refunded($plugin, $kept);
            case SubscriptionReportType::PaymentFailed:
                $this->notPaid->failed($plugin, $kept, $report->payerAddress);

                return true;
            case SubscriptionReportType::Ended:
                $this->ends->ended($plugin, $kept, $report->payerAddress);

                return true;
            case SubscriptionReportType::Other:
                break;
        }
        $this->log->info('A subscription report is kept in its history and acted on by nobody', ['pluginId' => $plugin->id->value, 'type' => $report->type->value]);

        return true;
    }

    /**
     * Whether the report is kept already.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  SubscriptionReport  $report  The report.
     */
    private function kept(int $pluginKey, SubscriptionReport $report): bool
    {
        $query = LegacySubscriptionReport::query()->where('plugin_id', $pluginKey)->where('subscription_reference', $report->subscriptionKey)->where('type', $report->type->value);
        foreach (['payment_reference' => $report->paymentReference, 'provider_status' => $report->providerStatus, 'refund_reference' => $report->refundReference] as $column => $value) {
            $value === null ? $query->whereNull($column) : $query->where($column, $value);
        }

        return $query->exists();
    }

    /**
     * Keep the report in its subscription's history, in the system's own terms.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  SubscriptionReport  $report  The report.
     */
    private function keep(int $pluginKey, SubscriptionReport $report): LegacySubscriptionReport
    {
        $kept = new LegacySubscriptionReport([
            'plugin_id' => $pluginKey,
            'subscription_reference' => $report->subscriptionKey,
            'type' => $report->type,
            'payment_reference' => $report->paymentReference,
            'provider_status' => $report->providerStatus,
            'refund_reference' => $report->refundReference,
            'amount' => $report->amount?->amount,
            'currency' => $report->amount?->currency,
            'interval_months' => $report->intervalMonths,
            'reported_at' => $report->at,
        ]);
        $kept->save();

        return $kept;
    }
}
