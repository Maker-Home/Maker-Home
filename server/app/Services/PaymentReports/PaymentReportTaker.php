<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeState;
use App\Jobs\PaymentReports\CarryOutRefund;
use App\Jobs\Payments\CarryOutCharge;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Services\Ledger\Ledger;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\ChargeWorker;
use App\Services\Payments\PaymentMethods;
use App\Support\ActedBy;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Payments\PaymentsQueue;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * The core's taker of what payment plugins report (docs/design.md section 8.2, INT-16, PAY-10, PAY-11,
 * PAY-20; decisions 27 and 28 of the plan): the worker of an incoming call hands it each report with the
 * plugin that proved the call, inside the call's transaction, and it decides what each means. Nothing here
 * calls a plugin or the charge's worker: a report is a prompt, so a charge it names that is not settled has
 * the worker's own job pushed, and the worker reads the charge at its payment company under the charge's
 * lock and records it once; a refund ordered here that is not settled has its worker's job pushed the same
 * way.
 *
 * A refund made at the payment company, of a payment a plugin took here, is recorded on the ledger by
 * itself, whole, over what is left of the lines the payment paid and then the credit it left, under a
 * reference made from the company's own id for it, so the same report twice gives back once; while a refund ordered here of the
 * same charge is under way, it waits, since it may be that one. A dispute is recorded, announced and
 * queued ({@see Disputes}). A method the payment company updated, such as an expired card it renewed, has
 * its hints brought up to date, and one it removed is ended (PAY-20); a report of a method that matches none
 * is let go and never kept, since it names the method by its token.
 *
 * A report that contradicts a charge or a refund ordered here that is settled already, saying it succeeded
 * of one that failed or was dropped, or failed of one that succeeded, is recorded on it and logged at
 * error, and the record waits for an admin to settle it by hand ({@see ChargeWorker::settleByHand()},
 * {@see RefundWorker::settleByHand()}); the settling jobs log it again on each run until then.
 *
 * A report of a charge, a refund or a dispute that matches no charge yet is kept and taken, never refused
 * ({@see KeptPaymentReports}), and taken again by a job of its own every ten minutes until its charge is
 * recorded. The same report twice records once.
 */
final readonly class PaymentReportTaker implements PaymentReports
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a kept report is taken again in. Its default connection is asked at each call.
     * @param  KeptPaymentReports  $kept  The reports that matched no charge.
     * @param  Disputes  $disputes  The disputes.
     * @param  PaymentMethods  $methods  The saved methods.
     * @param  Ledger  $ledger  Records a refund made at the payment company.
     * @param  Dispatcher  $jobs  Pushes the workers' jobs.
     * @param  PaymentsQueue  $queue  The queue they go on.
     * @param  LoggerInterface  $log  The log.
     * @param  MembershipDays  $days  The organization's days, which a refund made at the company counts on.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private KeptPaymentReports $kept,
        private Disputes $disputes,
        private PaymentMethods $methods,
        private Ledger $ledger,
        private Dispatcher $jobs,
        private PaymentsQueue $queue,
        private LoggerInterface $log,
        private MembershipDays $days,
    ) {}

    /**
     * Take one report: act on it, or keep it until its charge is recorded. Taking the same report twice has
     * no further effect.
     *
     * @param  InstalledPlugin  $plugin  The plugin whose proven call carried it.
     * @param  PaymentReport  $report  The report.
     */
    #[\Override]
    public function record(InstalledPlugin $plugin, PaymentReport $report): true
    {
        if ($plugin->recordId === null) {
            $this->log->warning('A payment report came from a plugin with no record, and is let go', ['pluginId' => $plugin->id->value, 'type' => $report->type->value]);

            return true;
        }
        if (! $this->take($plugin, $report)) {
            $this->kept->keep($plugin, $report);
            $this->log->info('A payment report matched no charge yet, and is kept', ['pluginId' => $plugin->id->value, 'type' => $report->type->value]);
        }

        return true;
    }

    /**
     * Let go of each report kept past its age, then take again every one kept, oldest first and the whole
     * table in batches, each in a transaction of its own: one that now matches is taken and forgotten.
     * Called by the job that matches kept reports, outside any transaction.
     *
     * @return int How many were matched.
     */
    public function takeKeptAgain(): int
    {
        $letGo = $this->kept->letGoOfOld();
        if ($letGo > 0) {
            $this->log->warning('Payment reports that matched no charge for too long were let go', ['reports' => $letGo]);
        }
        $matched = 0;
        $after = 0;
        do {
            $batch = $this->kept->after($after);
            foreach ($batch as $row) {
                $after = $row['id'];
                $plugin = $this->methods->installedPlugin($row['pluginKey']);
                if ($plugin === null) {
                    continue;
                }
                $taken = $this->connections->connection()->transaction(function () use ($plugin, $row): bool {
                    if (! $this->take($plugin, $row['report'])) {
                        return false;
                    }
                    $this->kept->forget($row['id']);

                    return true;
                });
                $matched += $taken ? 1 : 0;
            }
        } while (count($batch) === KeptPaymentReports::BATCH);
        $this->log->info('Kept payment reports taken again', ['matched' => $matched, 'kept' => $this->kept->count()]);

        return $matched;
    }

    /**
     * Act on a report; false where it matches no charge yet, so it is kept.
     *
     * @param  InstalledPlugin  $plugin  Its plugin, with a record.
     * @param  PaymentReport  $report  The report.
     */
    private function take(InstalledPlugin $plugin, PaymentReport $report): bool
    {
        return match ($report->type) {
            PaymentReportType::Charge => $this->charge($plugin, $report),
            PaymentReportType::Refund => $this->refund($plugin, $report),
            PaymentReportType::Dispute => $this->dispute($plugin, $report),
            PaymentReportType::MethodUpdated, PaymentReportType::MethodRemoved => $this->method($plugin, $report),
        };
    }

    /**
     * A charge moved on: one not settled is handed to its worker, which reads it at its payment company.
     *
     * @param  InstalledPlugin  $plugin  Its plugin.
     * @param  PaymentReport  $report  The report.
     */
    private function charge(InstalledPlugin $plugin, PaymentReport $report): bool
    {
        $charge = $this->chargeOf($plugin, $report->referenceId, $report->providerReference);
        if ($charge === null) {
            return false;
        }
        if (! $charge->state->isSettled()) {
            $this->jobs->dispatch((new CarryOutCharge($charge->public_id))->onQueue($this->queue->name));
            $this->log->info('A payment report prompts its charge to be read', ['chargeId' => $charge->public_id]);

            return true;
        }
        $taken = $charge->state === PaymentsChargeState::Succeeded;
        if ($this->contradicts($report->outcome, $taken)) {
            $fresh = Charge::query()->whereKey($charge->id)->lockForUpdate()->firstOrFail();
            if ($fresh->reported_outcome !== $report->outcome) {
                $fresh->fill(['reported_outcome' => $report->outcome, 'reported_at' => $report->at]);
                $fresh->save();
            }
            $this->log->error('A payment report contradicts how a charge was settled, and waits for an admin to settle it by hand', ['chargeId' => $charge->public_id, 'state' => $charge->state->value, 'reported' => $report->outcome?->value]);
        }

        return true;
    }

    /**
     * Whether a report's outcome contradicts a settled record: it says succeeded of one that was not taken
     * here, or failed of one that was. Pending, or no outcome, contradicts nothing.
     *
     * @param  ?PaymentOutcome  $reported  What the report says.
     * @param  bool  $taken  Whether the record was settled here as having moved the money.
     */
    private function contradicts(?PaymentOutcome $reported, bool $taken): bool
    {
        return ($reported === PaymentOutcome::Succeeded && ! $taken) || ($reported === PaymentOutcome::Failed && $taken);
    }

    /**
     * A refund moved on: one ordered here and not settled is handed to its worker; one made at the payment
     * company is recorded on the ledger, once its charge's payment is recorded and no refund ordered here
     * of the same charge is under way.
     *
     * @param  InstalledPlugin  $plugin  Its plugin.
     * @param  PaymentReport  $report  The report.
     */
    private function refund(InstalledPlugin $plugin, PaymentReport $report): bool
    {
        $order = $this->orderOf($plugin, $report);
        if ($order !== null) {
            if ($order->state->isUnderWay()) {
                $this->jobs->dispatch((new CarryOutRefund($order->public_id))->onQueue($this->queue->name));
            } elseif (in_array($order->state, [PaymentReportsRefundState::Succeeded, PaymentReportsRefundState::Failed], true) && $this->contradicts($report->outcome, $order->state === PaymentReportsRefundState::Succeeded)) {
                $fresh = RefundOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
                if ($fresh->reported_outcome !== $report->outcome) {
                    $fresh->fill(['reported_outcome' => $report->outcome, 'reported_at' => $report->at]);
                    $fresh->save();
                }
                $this->log->error('A payment report contradicts how a refund was settled, and waits for an admin to settle it by hand', ['refundOrderId' => $order->public_id, 'state' => $order->state->value, 'reported' => $report->outcome?->value]);
            }

            return true;
        }
        $charge = $this->chargeOf($plugin, null, $report->chargeProviderReference);
        $payment = $charge === null ? null : Payment::query()->where('reference', $charge->public_id)->first();
        if ($charge === null || $payment === null) {
            return false;
        }
        $underWay = array_map(static fn (PaymentReportsRefundState $state): string => $state->value, array_values(array_filter(PaymentReportsRefundState::cases(), static fn (PaymentReportsRefundState $state): bool => $state->isUnderWay())));
        if (RefundOrder::query()->where('charge_id', $charge->id)->whereIn('state', $underWay)->exists()) {
            return false;
        }
        if ($report->outcome !== PaymentOutcome::Succeeded) {
            return true;
        }
        $this->recordMadeAtProvider($plugin, $report, $payment);

        return true;
    }

    /**
     * Record a refund made at the payment company on the ledger, by the system: over what is left of the
     * lines its payment paid, then the credit the payment left, as a void leaves it, and what neither can
     * take kept on the refund as not applied ({@see Ledger::refundAsMade()}), on the day the report says it
     * happened, in the organization's time zone (D310). The money is gone, so it is always recorded.
     *
     * @param  InstalledPlugin  $plugin  Its plugin.
     * @param  PaymentReport  $report  The report, of a refund that succeeded.
     * @param  Payment  $payment  The payment it gives back of.
     */
    private function recordMadeAtProvider(InstalledPlugin $plugin, PaymentReport $report, Payment $payment): void
    {
        $context = ['pluginId' => $plugin->id->value, 'paymentId' => $payment->public_id];
        if ($report->amount === null || $report->amount->amount <= 0 || $report->amount->currency !== $payment->currency) {
            $this->log->error('A refund made at a payment company names no amount this payment can give back, and waits for an admin', $context);

            return;
        }
        $recorded = $this->ledger->refundAsMade($payment, 'company:'.$plugin->id->value.':'.$report->providerReference, 'Refunded at the payment company.', $report->amount->amount, by: ActedBy::system(), givenBackOn: $this->days->dayOf($report->at));
        if ($recorded instanceof Refusal) {
            $this->log->error('A refund made at a payment company could not be recorded, and waits for an admin', [...$context, 'code' => $recorded->code->value]);

            return;
        }
        $this->log->info('A refund made at a payment company was recorded', [...$context, 'refundId' => $recorded->public_id]);
    }

    /**
     * A dispute opened or decided: recorded where its charge is known here.
     *
     * @param  InstalledPlugin  $plugin  Its plugin.
     * @param  PaymentReport  $report  The report.
     */
    private function dispute(InstalledPlugin $plugin, PaymentReport $report): bool
    {
        $charge = $this->chargeOf($plugin, null, $report->chargeProviderReference);
        if ($charge === null || $report->disputeStatus === null) {
            return false;
        }
        $this->disputes->record($plugin, $charge, $report->providerReference, $report->disputeStatus, $report->at, $report->amount);

        return true;
    }

    /**
     * A method the payment company changed: brought up to date or ended, and never kept.
     *
     * @param  InstalledPlugin  $plugin  Its plugin.
     * @param  PaymentReport  $report  The report.
     */
    private function method(InstalledPlugin $plugin, PaymentReport $report): bool
    {
        $method = $this->methods->findChangedAtProvider($plugin, $report->providerReference, $report->method);
        if ($method === null) {
            $this->log->info('A report of a saved method matches none kept here, and is let go', ['pluginId' => $plugin->id->value, 'type' => $report->type->value]);
        }

        return true;
    }

    /**
     * The charge a report names at its plugin, by the system's own id or the payment company's; null for none.
     *
     * @param  InstalledPlugin  $plugin  Its plugin.
     * @param  ?string  $reference  The system's own id.
     * @param  ?string  $providerReference  The company's own id.
     */
    private function chargeOf(InstalledPlugin $plugin, ?string $reference, ?string $providerReference): ?Charge
    {
        $charge = $reference === null ? null : Charge::query()->where('plugin_id', $plugin->recordId)->where('public_id', $reference)->first();
        if ($charge === null && $providerReference !== null) {
            $charge = Charge::query()->where('plugin_id', $plugin->recordId)->where('company_reference', $providerReference)->first();
        }

        return $charge;
    }

    /**
     * The refund ordered here that a report names, by the system's own id or the payment company's; null for none.
     *
     * @param  InstalledPlugin  $plugin  Its plugin.
     * @param  PaymentReport  $report  The report of a refund.
     */
    private function orderOf(InstalledPlugin $plugin, PaymentReport $report): ?RefundOrder
    {
        $order = $report->referenceId === null ? null : RefundOrder::query()->where('plugin_id', $plugin->recordId)->where('public_id', $report->referenceId)->first();

        return $order ?? RefundOrder::query()->where('plugin_id', $plugin->recordId)->where('company_reference', $report->providerReference)->first();
    }
}
