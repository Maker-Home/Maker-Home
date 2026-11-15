<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentReportKind;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Jobs\PaymentReports\CarryOutRefund;
use App\Jobs\Payments\CarryOutCharge;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Services\Ledger\Ledger;
use App\Services\Payments\PaymentMethods;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\NewRefund;
use App\Support\Ledger\RefundPart;
use App\Support\Payments\PaymentsQueue;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;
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
 * itself, spread over what is left of the lines the payment paid, under a reference made from the
 * company's own id for it, so the same report twice gives back once; while a refund ordered here of the
 * same charge is under way, it waits, since it may be that one. A dispute is recorded, announced and
 * queued ({@see Disputes}). A method the payment company updated, such as an expired card it renewed, has
 * its hints brought up to date, and one it removed is ended (PAY-20); a report of a method that matches none
 * is let go and never kept, since it names the method by its token.
 *
 * A report of a charge, a refund or a dispute that matches no charge yet is kept and taken, never refused
 * ({@see KeptPaymentReports}), and taken again by a job of its own every ten minutes until its charge is
 * recorded. The same report twice records once.
 */
final readonly class PaymentReportTaker implements PaymentReports
{
    /**
     * @param  ConnectionInterface  $database  The transaction a kept report is taken again in.
     * @param  KeptPaymentReports  $kept  The reports that matched no charge.
     * @param  RefundOrders  $refunds  The refunds ordered here, and what is left of a payment.
     * @param  Disputes  $disputes  The disputes.
     * @param  PaymentMethods  $methods  The saved methods.
     * @param  Ledger  $ledger  Records a refund made at the payment company.
     * @param  Dispatcher  $jobs  Pushes the workers' jobs.
     * @param  PaymentsQueue  $queue  The queue they go on.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionInterface $database,
        private KeptPaymentReports $kept,
        private RefundOrders $refunds,
        private Disputes $disputes,
        private PaymentMethods $methods,
        private Ledger $ledger,
        private Dispatcher $jobs,
        private PaymentsQueue $queue,
        private LoggerInterface $log,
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
            $this->log->warning('A payment report came from a plugin with no record, and is let go', ['pluginId' => $plugin->id->value, 'kind' => $report->kind->value]);

            return true;
        }
        if (! $this->take($plugin, $report)) {
            $this->kept->keep($plugin, $report);
            $this->log->info('A payment report matched no charge yet, and is kept', ['pluginId' => $plugin->id->value, 'kind' => $report->kind->value]);
        }

        return true;
    }

    /**
     * Take again each report kept, oldest first, each in a transaction of its own: one that now matches is
     * taken and forgotten. Called by the job that matches kept reports, outside any transaction.
     *
     * @return int How many were matched.
     */
    public function takeKeptAgain(): int
    {
        $matched = 0;
        foreach ($this->kept->oldest() as $row) {
            $plugin = $this->methods->installedPlugin($row['pluginKey']);
            if ($plugin === null) {
                continue;
            }
            $taken = $this->database->transaction(function () use ($plugin, $row): bool {
                if (! $this->take($plugin, $row['report'])) {
                    return false;
                }
                $this->kept->forget($row['id']);

                return true;
            });
            $matched += $taken ? 1 : 0;
        }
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
        return match ($report->kind) {
            PaymentReportKind::Charge => $this->charge($plugin, $report),
            PaymentReportKind::Refund => $this->refund($plugin, $report),
            PaymentReportKind::Dispute => $this->dispute($plugin, $report),
            PaymentReportKind::MethodUpdated, PaymentReportKind::MethodRemoved => $this->method($plugin, $report),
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
        $charge = $this->chargeOf($plugin, $report->reference, $report->companyReference);
        if ($charge === null) {
            return false;
        }
        if (! $charge->state->isSettled()) {
            $this->jobs->dispatch((new CarryOutCharge($charge->public_id))->onQueue($this->queue->name));
            $this->log->info('A payment report prompts its charge to be read', ['chargeId' => $charge->public_id]);
        }

        return true;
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
            }

            return true;
        }
        $charge = $this->chargeOf($plugin, null, $report->chargeCompanyReference);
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
        $this->madeAtCompany($plugin, $report, $payment);

        return true;
    }

    /**
     * Record a refund made at the payment company on the ledger, spread over what is left of the lines its
     * payment paid, by the system.
     *
     * @param  InstalledPlugin  $plugin  Its plugin.
     * @param  PaymentReport  $report  The report, of a refund that succeeded.
     * @param  Payment  $payment  The payment it gives back of.
     */
    private function madeAtCompany(InstalledPlugin $plugin, PaymentReport $report, Payment $payment): void
    {
        $context = ['pluginId' => $plugin->id->value, 'paymentId' => $payment->public_id];
        if ($report->amount === null || $report->amount->amount === 0 || $report->amount->currency !== $payment->currency) {
            $this->log->error('A refund made at a payment company names no amount this payment can give back, and waits for an admin', $context);

            return;
        }
        $this->refunds->lockPayer($payment);
        $reference = 'company:'.$plugin->id->value.':'.$report->companyReference;
        if (Refund::query()->where('reference', $reference)->exists()) {
            return;
        }
        $parts = $this->refunds->spread($payment, $report->amount->amount);
        if ($parts instanceof Refusal) {
            $this->log->error('A refund made at a payment company is more than is left of its payment, and waits for an admin', $context);

            return;
        }
        $recorded = $this->ledger->refund(new NewRefund($payment, $reference, 'Given back at the payment company.', array_map(static fn (array $part): RefundPart => new RefundPart($part[0], $part[1]), $parts)));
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
        $charge = $this->chargeOf($plugin, null, $report->chargeCompanyReference);
        if ($charge === null || $report->disputeStatus === null) {
            return false;
        }
        $this->disputes->record($plugin, $charge, $report->companyReference, $report->disputeStatus, $report->at, $report->amount);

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
        $method = $this->methods->changedAtCompany($plugin, $report->companyReference, $report->method);
        if ($method === null) {
            $this->log->info('A report of a saved method matches none kept here, and is let go', ['pluginId' => $plugin->id->value, 'kind' => $report->kind->value]);
        }

        return true;
    }

    /**
     * The charge a report names at its plugin, by the system's own id or the payment company's; null for none.
     *
     * @param  InstalledPlugin  $plugin  Its plugin.
     * @param  ?string  $reference  The system's own id.
     * @param  ?string  $companyReference  The company's own id.
     */
    private function chargeOf(InstalledPlugin $plugin, ?string $reference, ?string $companyReference): ?Charge
    {
        $charge = $reference === null ? null : Charge::query()->where('plugin_id', $plugin->recordId)->where('public_id', $reference)->first();
        if ($charge === null && $companyReference !== null) {
            $charge = Charge::query()->where('plugin_id', $plugin->recordId)->where('company_reference', $companyReference)->first();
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
        $order = $report->reference === null ? null : RefundOrder::query()->where('plugin_id', $plugin->recordId)->where('public_id', $report->reference)->first();

        return $order ?? RefundOrder::query()->where('plugin_id', $plugin->recordId)->where('company_reference', $report->companyReference)->first();
    }
}
