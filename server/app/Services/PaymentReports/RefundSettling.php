<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Contracts\SettingsReader;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Jobs\PaymentReports\CarryOutRefund;
use App\Jobs\PaymentReports\SettlePendingRefunds;
use App\Models\PaymentReports\RefundOrder;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Payments\PaymentsQueue;
use App\Support\Payments\PaymentsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * What refunds wait on a payment company, handed back to the worker (docs/design.md PAY-10, PAY-16): the
 * work of {@see SettlePendingRefunds}. A refund pending is pushed each run, since sending it again under
 * its key is how its outcome is learnt; one sent, or confirmed and not sent, longer ago than the payments
 * part's setting is pushed too, so a worker waiting on its plugin is never overtaken. A refund stuck past
 * the payments part's age ({@see RefundWorker::isStuck()}) is reported at error on each run, naming it,
 * until an admin settles it by hand, and so is a settled refund that a later report contradicts. It decides nothing, and a job pushed twice is worked once.
 */
final readonly class RefundSettling
{
    /** How many rows each chunk of a walk reads. */
    private const int CHUNK = 500;

    /**
     * @param  SettingsReader  $settings  How long a refund sent is left alone.
     * @param  ClockInterface  $clock  The time now.
     * @param  Dispatcher  $jobs  Pushes the worker's jobs.
     * @param  PaymentsQueue  $queue  The queue they go on.
     * @param  RefundWorker  $worker  Whether a refund is stuck.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private SettingsReader $settings,
        private ClockInterface $clock,
        private Dispatcher $jobs,
        private PaymentsQueue $queue,
        private RefundWorker $worker,
        private LoggerInterface $log,
    ) {}

    /**
     * How many refunds a plugin has confirmed and not yet settled, for whether it may be switched off.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    public function waitingAt(InstalledPlugin $plugin): int
    {
        return $plugin->recordId === null ? 0 : RefundOrder::query()->where('plugin_id', $plugin->recordId)
            ->whereIn('state', [PaymentReportsRefundState::Ordered->value, PaymentReportsRefundState::Sending->value, PaymentReportsRefundState::Pending->value])->count();
    }

    /**
     * Push the worker's job for every refund that waits, and report each that is stuck.
     *
     * @return int How many jobs were pushed.
     */
    public function pushWaiting(): int
    {
        $before = CarbonImmutable::instance($this->clock->now())->subSeconds($this->settings->integer(PaymentsSettings::SETTLE_SENDING_AFTER_SECONDS))->format('Y-m-d H:i:s.uP');
        $pushed = 0;
        $stuck = 0;
        foreach ([
            RefundOrder::query()->where('state', PaymentReportsRefundState::Pending->value),
            RefundOrder::query()->where('state', PaymentReportsRefundState::Sending->value)->where('sent_at', '<', $before),
            RefundOrder::query()->where('state', PaymentReportsRefundState::Ordered->value)->where('confirmed_at', '<', $before),
        ] as $waiting) {
            foreach ($waiting->lazyById(self::CHUNK) as $order) {
                $this->jobs->dispatch((new CarryOutRefund($order->public_id))->onQueue($this->queue->name));
                $pushed++;
                if ($this->worker->isStuck($order)) {
                    $stuck++;
                    $this->log->error('A refund cannot be settled and waits for an admin to settle it by hand', ['refundOrderId' => $order->public_id, 'state' => $order->state->value]);
                }
            }
        }
        $contradicted = 0;
        foreach (RefundOrder::query()->whereNotNull('reported_outcome')->lazyById(self::CHUNK) as $order) {
            $contradicted++;
            $this->log->error('A payment report contradicts how a refund was settled, and it waits for an admin to settle it by hand', ['refundOrderId' => $order->public_id, 'state' => $order->state->value, 'reported' => $order->reported_outcome?->value]);
        }
        $this->log->info('Refunds waiting on plugins pushed again', ['refunds' => $pushed, 'stuck' => $stuck, 'contradicted' => $contradicted]);

        return $pushed;
    }
}
