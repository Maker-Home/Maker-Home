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
use Illuminate\Database\ConnectionInterface;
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
 * payment received is then recorded against its member, or held ({@see LegacySubscriptionPayments}),
 * whatever its time. Every other type of report is kept in the history and acted on by nothing yet.
 */
final readonly class LegacySubscriptionReportTaker implements SubscriptionReports
{
    /** How long a report waits for another report of the same subscription, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionInterface  $database  The transaction a report is taken in.
     * @param  NamedLock  $locks  Each subscription's lock.
     * @param  LegacySubscriptionPayments  $payments  Records a payment received.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionInterface $database,
        private NamedLock $locks,
        private LegacySubscriptionPayments $payments,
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
     * Take one report: keep it once in its subscription's history, and record a payment it reports. Taking
     * the same report twice has no further effect.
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

        return $this->database->transaction(function () use ($plugin, $pluginKey, $report): true|Refusal {
            if (! $this->locks->takeForTransaction(self::lockOf($pluginKey, $report->subscriptionKey), self::LOCK_WAIT_SECONDS)) {
                return new Refusal(RefusalCode::Unavailable, 'This subscription\'s report cannot be taken now. It is tried again.', 'Another report of the same subscription held its lock past the wait.');
            }
            if ($this->kept($pluginKey, $report)) {
                return true;
            }
            $this->keep($pluginKey, $report);
            if ($report->type === SubscriptionReportType::PaymentReceived && $report->amount !== null && $report->amount->amount > 0) {
                return $this->payments->received($plugin, $report);
            }
            $this->log->info('A subscription report is kept in its history and acted on by nothing', ['pluginId' => $plugin->id->value, 'type' => $report->type->value]);

            return true;
        });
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
        foreach (['payment_reference' => $report->paymentReference, 'company_status' => $report->companyStatus, 'refund_reference' => $report->refundReference] as $column => $value) {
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
    private function keep(int $pluginKey, SubscriptionReport $report): void
    {
        (new LegacySubscriptionReport([
            'plugin_id' => $pluginKey,
            'subscription_reference' => $report->subscriptionKey,
            'type' => $report->type,
            'payment_reference' => $report->paymentReference,
            'company_status' => $report->companyStatus,
            'refund_reference' => $report->refundReference,
            'amount' => $report->amount?->amount,
            'currency' => $report->amount?->currency,
            'interval_months' => $report->intervalMonths,
            'reported_at' => $report->at,
        ]))->save();
    }
}
