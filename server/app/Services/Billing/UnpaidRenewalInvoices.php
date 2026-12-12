<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Ledger\ChargesUnderWay;
use App\Contracts\NamedLock;
use App\Contracts\Recovery\OpenRecoveryCaseRequest;
use App\Contracts\Recovery\RecoveryCaseRepository;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Recovery\RecoveryCause;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCaseLine;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\PaymentMethods;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Log\LoggerInterface;

/**
 * The renewals by invoice that were not paid (docs/design.md PAY-8, PAY-13, PAY-22, MIG-27). A membership
 * that renews by invoice has no charge that can fail: its invoice is raised on the due day, told to the
 * payer, and nothing is charged. Where its term's line still owes something on the day after the
 * invoice's due day, a case of a failed payment opens for it under the cause `invoiceNotPaid`, which names
 * no charge and is never retried, so that the member is followed up like any other: the sequence with the
 * case's link, the task list and the payments board, the final notice and what comes after a lapse.
 *
 * A line is followed up once: one that a case has ever held, open or closed, opens none again, and a
 * thing has one open case, so a second term not paid joins the case already open. A line a renewal's
 * charge was ordered for is not one of these, since the charge's own outcome opens its case, but for a
 * charge that succeeded and whose payment paid nothing of the line, as where its handler threw (PAY-24),
 * once nothing of that payment's credit awaits a decision any more (the refund made at once took it, or
 * the treasurer refunded or released it): that term is followed up here the same way, whatever way its
 * membership renews. While the credit awaits, the refund under way or the treasurer's list follows it. Nor is one a
 * charge on its way pays, one whose term has ended ({@see EndedTerms}), or one of an invoice an import
 * brought. The case is recovered when the invoice is paid by any means, and has ended when the term ends
 * unpaid, as any case is. Nothing here charges anything or asks anything of a payment company.
 */
final readonly class UnpaidRenewalInvoices
{
    /** How many lines are read at a time. */
    private const int BATCH = 200;

    /** How long a payer's turn waits for another write of their account, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  A transaction for each line. Its default connection is asked at each call.
     * @param  NamedLock  $locks  The payer's locks, in the order the billing run takes them.
     * @param  LedgerReader  $reader  The membership terms' lines that still owe something.
     * @param  RenewalsByInvoice  $byInvoice  Whether a membership renews by invoice.
     * @param  EndedTerms  $endedTerms  Whether a line's term has ended.
     * @param  ChargesUnderWay  $charges  Whether a charge on its way pays a line.
     * @param  RecoveryCaseRepository  $cases  Opens each case.
     * @param  MembershipDays  $days  Today.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private LedgerReader $reader,
        private RenewalsByInvoice $byInvoice,
        private EndedTerms $endedTerms,
        private ChargesUnderWay $charges,
        private RecoveryCaseRepository $cases,
        private MembershipDays $days,
        private LoggerInterface $log,
    ) {}

    /**
     * Open a case for each renewal by invoice still not paid after its due day, once for each line.
     *
     * @return int How many lines were followed up now.
     */
    public function openDue(): int
    {
        $today = $this->days->today();
        $opened = 0;
        $after = 0;
        do {
            $batch = $this->reader->owingLinesAfter([InvoiceLineType::MembershipTerm], $after, self::BATCH);
            foreach ($batch as $line) {
                $after = $line->id;
                $opened += $this->followUp($line, $today) ? 1 : 0;
            }
        } while (count($batch) === self::BATCH);

        return $opened;
    }

    /**
     * Open the case of one line, where it is a renewal by invoice not paid past its due day and not
     * followed up before. Each line is taken in a transaction of its own, under its payer's locks.
     *
     * @param  InvoiceLine  $line  A line of a membership's term that still owes something.
     * @param  string  $today  Today, `Y-m-d`.
     * @return bool Whether a case took the line now.
     */
    private function followUp(InvoiceLine $line, string $today): bool
    {
        $invoice = Invoice::query()->whereKey($line->invoice_id)->first();
        if ($invoice === null || $invoice->type !== LedgerInvoiceType::Renewal || $invoice->due_on >= $today || $this->heldByACase($line) || $this->charged($line)) {
            return false;
        }
        $membership = Membership::query()->where('public_id', $line->for_record)->first();
        if ($membership === null || (! $this->byInvoice->renewsByInvoice($membership) && ! $this->givenBackUnpaid($line))) {
            return false;
        }

        return $this->connections->connection()->transaction(function () use ($line, $invoice): bool {
            $payerKey = $invoice->presentPayerKey();
            if (! $this->locks->acquireForTransaction(BillingSchedule::LOCK.$payerKey, self::LOCK_WAIT_SECONDS)
                || ! $this->locks->acquireForTransaction(PaymentMethods::personLock($payerKey), self::LOCK_WAIT_SECONDS)
                || ! $this->locks->acquireForTransaction(Ledger::payerLock($payerKey), self::LOCK_WAIT_SECONDS)) {
                $this->log->info('A renewal by invoice not paid waits for the next run, as its payer\'s account is being written', ['lineId' => $line->public_id]);

                return false;
            }
            if ($this->heldByACase($line) || $this->endedTerms->hasEnded($line) || $this->charges->hasChargeForAny([$line])) {
                return false;
            }
            $payer = Person::query()->whereKey($payerKey)->first();
            if ($payer === null) {
                return false;
            }
            $case = $this->cases->open(new OpenRecoveryCaseRequest(InvoiceLineType::MembershipTerm, $line->for_record, $payer->public_id, [$line->public_id], RecoveryCause::InvoiceNotPaid));
            if ($case instanceof Refusal) {
                $this->log->info('A renewal by invoice not paid opened no case', ['lineId' => $line->public_id, 'code' => $case->code->value]);

                return false;
            }
            $this->log->info('A case of a renewal by invoice not paid is open', ['lineId' => $line->public_id, 'recoveryCaseId' => $case]);

            return true;
        });
    }

    /**
     * Whether a case, open or closed, has ever held a line.
     *
     * @param  InvoiceLine  $line  The line.
     */
    private function heldByACase(InvoiceLine $line): bool
    {
        return RecoveryCaseLine::query()->where('invoice_line_id', $line->id)->exists();
    }

    /**
     * Whether a renewal's charge was ordered for a line, so that its own outcome follows it up. A charge
     * that succeeded and whose payment paid nothing of the line (its handler threw, so the money was kept as
     * a credit awaiting a decision, PAY-24) is followed up by that credit while any of it awaits: by the
     * refund made at once, and where that fails or cannot be made, by the treasurer. Once nothing of it
     * awaits, refunded whole or released, it follows up nothing and does not count.
     *
     * @param  InvoiceLine  $line  The line.
     */
    private function charged(InvoiceLine $line): bool
    {
        return ChargeLine::query()->where('invoice_line_id', $line->id)
            ->whereIn('charge_id', $this->renewalCharges()->whereNotIn('id', $this->settledPayingNothingOf($line)))
            ->exists();
    }

    /**
     * Whether a renewal's charge of a line succeeded, its payment paid nothing of the line, and nothing of
     * that payment's credit awaits a decision any more: so the term is unpaid as a renewal by invoice is, the
     * money is no longer held here, and it is followed up the same way, whatever way the membership renews.
     *
     * @param  InvoiceLine  $line  The line.
     */
    private function givenBackUnpaid(InvoiceLine $line): bool
    {
        return $this->settledPayingNothingOf($line) !== [];
    }

    /**
     * The renewals' charges, as a read of their row keys.
     *
     * @return Builder<Charge>
     */
    private function renewalCharges(): Builder
    {
        return Charge::query()->where('origin', PaymentsChargeOrigin::Renewal->value)->select('id');
    }

    /**
     * The row keys of the renewals' charges of a line that succeeded, whose payment paid nothing of it, and
     * of whose payment's credit nothing awaits a decision any more: refunds took all of it, or the treasurer
     * released it. While a refund of it is under way, or it failed or could not be made, the credit awaits.
     *
     * @param  InvoiceLine  $line  The line.
     * @return list<int>
     */
    private function settledPayingNothingOf(InvoiceLine $line): array
    {
        $charges = Charge::query()->where('origin', PaymentsChargeOrigin::Renewal->value)->where('state', PaymentsChargeState::Succeeded->value)
            ->whereIn('id', ChargeLine::query()->select('charge_id')->where('invoice_line_id', $line->id))
            ->whereNotExists(static function (QueryBuilder $paid) use ($line): void {
                $paid->selectRaw('1')->from('payment_allocations')->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
                    ->whereColumn('payments.reference', 'charges.public_id')->where('payment_allocations.invoice_line_id', $line->id);
            })->get(['id', 'public_id']);
        $settled = [];
        foreach ($charges as $charge) {
            $payment = Payment::query()->where('reference', $charge->public_id)->first();
            if ($payment === null) {
                continue;
            }
            $awaiting = array_filter($this->reader->creditsOf($payment), static fn (array $credit): bool => $credit['awaiting'] && $credit['left'] > 0);
            if ($awaiting === []) {
                $settled[] = $charge->id;
            }
        }

        return $settled;
    }
}
