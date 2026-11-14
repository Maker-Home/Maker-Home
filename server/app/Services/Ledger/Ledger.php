<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\ActorContext;
use App\Contracts\HookAnnouncer;
use App\Contracts\NamedLock;
use App\Enums\ActorOrigin;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\LedgerAdjustmentKind;
use App\Enums\Ledger\LedgerOutsideMethod;
use App\Jobs\Ledger\SendLedgerNotice;
use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditPayout;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLinePriceChange;
use App\Models\Ledger\InvoiceLineTax;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundLine;
use App\Models\People\Person;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\NewRefund;
use App\Support\Ledger\PaidLine;
use App\Support\Ledger\PaidLineHandlerFailed;
use App\Support\Ledger\PricedLine;
use App\Support\Ledger\RefundShares;
use App\Support\Memberships\Money;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The one writer of the ledger (docs/design.md PAY-5, PAY-12, PAY-16, PAY-19, PAY-41, PAY-42, P7): it
 * raises an invoice from priced lines, records a payment and what it pays, records a refund, voids or
 * waives a line, gives and spends credit, orders and confirms a payout of credit, and writes what an
 * import brings without a word to anyone.
 *
 * Rows are only added. Every write of one payer's rows takes that payer's lock for its transaction, so two
 * payments never pay the same amount of one line. The same call made twice moves money once: an invoice
 * raised again with the same origin key, a payment or a refund recorded again with the same reference,
 * and a payout confirmed again are each answered with the first, and write nothing.
 *
 * What follows a paid line happens in the payment's transaction ({@see PaidLineHandlers}): when a line
 * becomes paid in full its kind's handler runs before the commit. A handler that throws has its payment
 * recorded again, in place of the first try, without any handler: as the payment and a credit to the payer
 * of the whole amount, awaiting the treasurer's decision. A payment received is never rolled back.
 *
 * A payment announces `payment.succeeded` and a refund `payment.refunded` where the row is written, and
 * each pushes the job that sends its notice; an invoice raised here pushes the job of `invoice.raised`,
 * which sends nothing if the invoice is paid by the time it runs. A row an import brings announces nothing,
 * runs no handler and sends nothing (MIG-22, MIG-23), and only an import run writes one: the ordinary
 * writer refuses an import run, and the import's writer anyone else.
 */
final readonly class Ledger
{
    /** How long a write waits for another write of the same payer's rows, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionInterface  $database  The database the rows are in.
     * @param  ActorContext  $actors  Who acts: an import run, or anyone else.
     * @param  LedgerReader  $reader  What the rows come to.
     * @param  PaidLineHandlers  $handlers  What follows a paid line of each kind.
     * @param  HookAnnouncer  $hooks  Announces a payment and a refund.
     * @param  Dispatcher  $jobs  Pushes the jobs that send the notices.
     * @param  NamedLock  $locks  Each payer's lock.
     * @param  ClockInterface  $clock  The time an invoice is raised.
     * @param  PublicIdGenerator  $ids  The reference of a payment made outside.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionInterface $database,
        private ActorContext $actors,
        private LedgerReader $reader,
        private PaidLineHandlers $handlers,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private NamedLock $locks,
        private ClockInterface $clock,
        private PublicIdGenerator $ids,
        private LoggerInterface $log,
    ) {}

    /**
     * Raise an invoice from priced lines (PAY-5, PAY-19, INT-10). Its lines that give back are spent on
     * its other lines at once, the rest of them kept as credit to the payer; a line they pay in full runs
     * its handler.
     *
     * @param  NewInvoice  $invoice  The invoice.
     * @return Invoice|Refusal A refusal with code `currencyRefused` for a line in another currency than the
     *                         organization's. One raised before with the same origin key is answered as it
     *                         is.
     *
     * @throws \LogicException When an import run calls it, or no transaction can take the payer's lock.
     */
    public function raise(NewInvoice $invoice): Invoice|Refusal
    {
        $this->refuseImport();

        return $this->raising($invoice, false);
    }

    /**
     * Record a payment and what it pays (PAY-5, PAY-12, PAY-16): each line in turn, up to what it owes,
     * the rest kept as credit to the payer. Each line it pays in full runs its handler; where one throws,
     * the payment is recorded as {@see recordAwaitingDecision()} records it.
     *
     * @param  NewPayment  $payment  The payment.
     * @return Payment|Refusal A refusal with code `currencyRefused` for an amount in another currency than
     *                         the organization's. One recorded before with the same reference is answered
     *                         as it is.
     *
     * @throws \LogicException When an import run calls it, a reference is used again for another payment,
     *                         or a line is not one the payer owes on.
     */
    public function recordPayment(NewPayment $payment): Payment|Refusal
    {
        $this->refuseImport();

        return $this->paying($payment, false);
    }

    /**
     * Record a payment without any handler (decision 11 of the plan): the payment, paying nothing, and a
     * credit to the payer of its whole amount, awaiting the treasurer's decision. It is the last resort of
     * a payment whose handler threw, and the charger calls it where a line can no longer be paid as it was
     * ordered. It announces and tells as any payment does.
     *
     * @param  NewPayment  $payment  The payment; its lines are not paid.
     * @return Payment|Refusal A refusal with code `currencyRefused` for an amount in another currency.
     *
     * @throws \LogicException When an import run calls it, or a reference is used again for another payment.
     */
    public function recordAwaitingDecision(NewPayment $payment): Payment|Refusal
    {
        $this->refuseImport();
        $refusal = $this->currencyRefusal([$payment->amount]);
        if ($refusal !== null) {
            return $refusal;
        }

        return $this->database->transaction(function () use ($payment): Payment {
            $this->lock($payment->payer);
            $existing = $this->existingPayment($payment);

            return $existing ?? $this->awaitingDecision($payment);
        });
    }

    /**
     * Record a payment made outside the system against an invoice (PAY-12): cash, a check or a bank
     * transfer, recorded by an admin, paying the invoice's lines in their order, what it pays beyond what
     * is owed kept as credit.
     *
     * @param  Invoice  $invoice  The invoice it pays.
     * @param  Money  $amount  How much.
     * @param  LedgerOutsideMethod  $method  How.
     * @param  string  $receivedOn  The day it was received, `Y-m-d`.
     * @param  ?string  $note  A note.
     * @param  ?Person  $recordedBy  The admin who records it.
     * @return Payment|Refusal A refusal with code `nothingOwed` for an invoice nothing is owed on, or
     *                         `currencyRefused` for an amount in another currency.
     *
     * @throws \LogicException When an import run calls it, or the invoice's payer is not on file.
     */
    public function recordOutsidePayment(Invoice $invoice, Money $amount, LedgerOutsideMethod $method, string $receivedOn, ?string $note, ?Person $recordedBy): Payment|Refusal
    {
        $this->refuseImport();
        $refusal = $this->currencyRefusal([$amount]);
        if ($refusal !== null) {
            return $refusal;
        }
        $payer = Person::query()->whereKey($invoice->payer_person_id)->first();
        if ($payer === null) {
            throw new \LogicException('An invoice\'s payer is always on file.');
        }

        return $this->database->transaction(function () use ($invoice, $payer, $amount, $method, $receivedOn, $note, $recordedBy): Payment|Refusal {
            $this->lock($payer);
            if ($this->reader->view($invoice)->owed() === 0) {
                return new Refusal(RefusalCode::NothingOwed, 'Nothing is owed on this invoice, so there is nothing to pay.', 'The invoice owes nothing; a payment beyond what is owed is recorded only against an invoice that owes something.');
            }
            $payment = new NewPayment($payer, $amount, $method->paymentMethod(), 'outside.'.$this->ids->next()->value, $receivedOn, $this->reader->linesOf($invoice), note: $note, recordedBy: $recordedBy);

            return $this->paying($payment, false);
        });
    }

    /**
     * Record a refund of a payment (PAY-10, PAY-69): what goes back of each line, split between the line's
     * price and each of its taxes in the shares they hold of the line's total, the rounding left on the
     * price. It moves no paid-through day and changes what is owed on no line (R164).
     *
     * @param  NewRefund  $refund  The refund.
     * @return Refund|Refusal A refusal with code `refundTooLarge` where a line is given back more than the
     *                        payment paid of it and earlier refunds left. One recorded before with the same
     *                        reference is answered as it is.
     *
     * @throws \LogicException When an import run calls it, or the reference is used again for another payment.
     */
    public function refund(NewRefund $refund): Refund|Refusal
    {
        $this->refuseImport();
        $payer = Person::query()->whereKey($refund->payment->payer_person_id)->first();
        if ($payer === null) {
            throw new \LogicException('A payment\'s payer is always on file.');
        }

        return $this->database->transaction(function () use ($refund, $payer): Refund|Refusal {
            $this->lock($payer);
            $existing = Refund::query()->where('reference', $refund->reference)->first();
            if ($existing !== null) {
                if ($existing->payment_id !== $refund->payment->id) {
                    throw new \LogicException('A refund\'s reference names one refund of one payment.');
                }

                return $existing;
            }
            foreach ($refund->parts as $part) {
                $left = $this->leftToRefund($refund->payment, $part->line);
                if ($part->amount > $left) {
                    return new Refusal(RefusalCode::RefundTooLarge, 'That is more than is left of the payment to give back.', "The line {$part->line->public_id} has {$left} left of this payment to give back.");
                }
            }
            $row = $this->create(new Refund, [
                'payment_id' => $refund->payment->id,
                'reference' => $refund->reference,
                'reason' => $refund->reason,
                'made_by_person_id' => $refund->madeBy?->id,
            ]);
            foreach ($refund->parts as $part) {
                $this->refundLine($row, $part->line, $part->amount);
            }
            $this->hooks->announce(HookName::PaymentRefunded, ['paymentId' => $refund->payment->public_id, 'refundId' => $row->public_id, 'personId' => $payer->public_id]);
            $this->jobs->dispatch(new SendLedgerNotice(LedgerNotices::REFUND_MADE, $row->public_id));

            return $row;
        });
    }

    /**
     * Void or waive part or all of what a line charges (PAY-5, P7): a row of its own that names the line.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  InvoiceLine  $line  One of its lines.
     * @param  LedgerAdjustmentKind  $kind  A void or a waiver.
     * @param  int  $amount  How much of what the line charges, in minor units, above nothing.
     * @param  string  $reason  Why.
     * @param  ?Person  $madeBy  The admin who makes it.
     * @return InvoiceAdjustment|Refusal A refusal with code `nothingOwed` where the line owes less than the
     *                                   amount: what was paid is given back by a refund, never voided.
     *
     * @throws \LogicException When an import run calls it, the line is not the invoice's or the amount is
     *                         not above nothing.
     */
    public function adjust(Invoice $invoice, InvoiceLine $line, LedgerAdjustmentKind $kind, int $amount, string $reason, ?Person $madeBy): InvoiceAdjustment|Refusal
    {
        $this->refuseImport();
        if ($line->invoice_id !== $invoice->id || $amount <= 0) {
            throw new \LogicException('An adjustment takes an amount above nothing off a line of its own invoice.');
        }
        $payer = Person::query()->whereKey($invoice->payer_person_id)->first();
        if ($payer === null) {
            throw new \LogicException('An invoice\'s payer is always on file.');
        }

        return $this->database->transaction(function () use ($line, $kind, $amount, $reason, $madeBy, $payer, $invoice): InvoiceAdjustment|Refusal {
            $this->lock($payer);
            $owed = $this->reader->figures([$line->id])[$line->id]->owed();
            if ($amount > $owed) {
                $words = LedgerAmounts::words(new Money($owed, $invoice->currency));

                return new Refusal(RefusalCode::NothingOwed, "Only {$words} is owed on that line. What was paid is given back by a refund.", "The line owes {$owed}; an adjustment takes no more than is owed.", ['amount' => "At most {$owed}."]);
            }

            return $this->create(new InvoiceAdjustment, [
                'invoice_line_id' => $line->id,
                'kind' => $kind,
                'amount' => $amount,
                'reason' => $reason,
                'made_by_person_id' => $madeBy?->id,
            ]);
        });
    }

    /**
     * Give a payer credit (PAY-41): an amount in their favor, spent against what they owe.
     *
     * @param  Person  $payer  The payer.
     * @param  Money  $amount  How much, above nothing.
     * @param  string  $reason  Why.
     * @return Credit|Refusal A refusal with code `currencyRefused` for an amount in another currency.
     *
     * @throws \LogicException When an import run calls it, or the amount is not above nothing.
     */
    public function giveCredit(Person $payer, Money $amount, string $reason): Credit|Refusal
    {
        $this->refuseImport();
        if ($amount->amount <= 0) {
            throw new \LogicException('A credit is above nothing.');
        }
        $refusal = $this->currencyRefusal([$amount]);
        if ($refusal !== null) {
            return $refusal;
        }

        return $this->database->transaction(function () use ($payer, $amount, $reason): Credit {
            $this->lock($payer);

            return $this->create(new Credit, ['payer_person_id' => $payer->id, 'amount' => $amount->amount, 'currency' => $amount->currency, 'reason' => $reason, 'from_payment_id' => null, 'from_line_id' => null, 'awaiting_decision' => false, 'brought_by_import' => false]);
        });
    }

    /**
     * Spend a payer's credit on what an invoice owes (PAY-41): the oldest credit first, each line in
     * turn. A line it pays in full runs its handler.
     *
     * @param  Invoice  $invoice  The invoice.
     * @return int How much was spent, in minor units.
     *
     * @throws \LogicException When an import run calls it, or the invoice's payer is not on file.
     */
    public function spendCredit(Invoice $invoice): int
    {
        $this->refuseImport();
        $payer = Person::query()->whereKey($invoice->payer_person_id)->first();
        if ($payer === null) {
            throw new \LogicException('An invoice\'s payer is always on file.');
        }

        return $this->database->transaction(function () use ($invoice, $payer): int {
            $this->lock($payer);
            $lines = array_values(array_filter($this->reader->linesOf($invoice), static fn (InvoiceLine $line): bool => $line->amount > 0));
            $spent = 0;
            foreach ($this->reader->creditsToSpend($payer) as ['credit' => $credit, 'left' => $left]) {
                [$paid, $paidInFull] = $this->allocate($lines, $left, ['credit_id' => $credit->id]);
                $spent += $paid;
                $this->runHandlers($invoice, $paidInFull, null);
            }

            return $spent;
        });
    }

    /**
     * Order a payer's credit paid out to them outside the system (PAY-41). Nothing is written to the
     * ledger: the credit is spent when the payout is confirmed.
     *
     * @param  Person  $payer  Whose credit.
     * @param  Money  $amount  How much, above nothing.
     * @param  LedgerOutsideMethod  $method  How it is paid.
     * @param  ?string  $note  A note.
     * @param  Person  $orderedBy  The admin who orders it.
     * @return CreditPayoutOrder|Refusal A refusal with code `notEnoughCredit` for more than the payer has
     *                                   in credit, or `currencyRefused` for another currency.
     *
     * @throws \LogicException When an import run calls it, or the amount is not above nothing.
     */
    public function orderPayout(Person $payer, Money $amount, LedgerOutsideMethod $method, ?string $note, Person $orderedBy): CreditPayoutOrder|Refusal
    {
        $this->refuseImport();
        if ($amount->amount <= 0) {
            throw new \LogicException('A payout is above nothing.');
        }
        $refusal = $this->currencyRefusal([$amount]);
        if ($refusal !== null) {
            return $refusal;
        }

        return $this->database->transaction(function () use ($payer, $amount, $method, $note, $orderedBy): CreditPayoutOrder|Refusal {
            $this->lock($payer);
            $refusal = $this->creditRefusal($payer, $amount);
            if ($refusal !== null) {
                return $refusal;
            }

            return $this->create(new CreditPayoutOrder, ['payer_person_id' => $payer->id, 'amount' => $amount->amount, 'currency' => $amount->currency, 'method' => $method, 'note' => $note, 'ordered_by_person_id' => $orderedBy->id]);
        });
    }

    /**
     * Confirm that a payout of credit was made (PAY-41, SEC-59): it spends the payer's credit by the
     * order's amount. An order confirmed before is answered with its confirmation, and spends nothing
     * again.
     *
     * @param  CreditPayoutOrder  $order  The order.
     * @param  Person  $confirmedBy  The admin who confirms it.
     * @return CreditPayout|Refusal A refusal with code `notEnoughCredit` where the payer no longer has the
     *                              order's amount in credit.
     *
     * @throws \LogicException When an import run calls it, or the order's payer is not on file.
     */
    public function confirmPayout(CreditPayoutOrder $order, Person $confirmedBy): CreditPayout|Refusal
    {
        $this->refuseImport();
        $payer = Person::query()->whereKey($order->payer_person_id)->first();
        if ($payer === null) {
            throw new \LogicException('A payout order\'s payer is always on file.');
        }

        return $this->database->transaction(function () use ($order, $confirmedBy, $payer): CreditPayout|Refusal {
            $this->lock($payer);
            $existing = $this->reader->payoutOf($order);
            if ($existing !== null) {
                return $existing;
            }
            $refusal = $this->creditRefusal($payer, new Money($order->amount, $order->currency));
            if ($refusal !== null) {
                return $refusal;
            }

            return $this->create(new CreditPayout, ['credit_payout_order_id' => $order->id, 'confirmed_by_person_id' => $confirmedBy->id]);
        });
    }

    /**
     * Write an invoice an import brings (MIG-2, MIG-22, MIG-23): as {@see raise()} writes one, marked as the
     * import's, announcing nothing, running no handler and sending nothing.
     *
     * @param  NewInvoice  $invoice  The invoice, with the import's own reference as its origin key.
     * @return Invoice|Refusal A refusal with code `currencyRefused` for a line in another currency.
     *
     * @throws \LogicException When anyone but an import run calls it.
     */
    public function bringInvoice(NewInvoice $invoice): Invoice|Refusal
    {
        $this->requireImport();

        return $this->raising($invoice, true);
    }

    /**
     * Write a payment an import brings (MIG-2, MIG-22, MIG-23): as {@see recordPayment()} writes one,
     * marked as the import's, announcing nothing, running no handler and sending nothing.
     *
     * @param  NewPayment  $payment  The payment, with the import's own reference.
     * @return Payment|Refusal A refusal with code `currencyRefused` for an amount in another currency.
     *
     * @throws \LogicException When anyone but an import run calls it.
     */
    public function bringPayment(NewPayment $payment): Payment|Refusal
    {
        $this->requireImport();

        return $this->paying($payment, true);
    }

    /**
     * Raise an invoice, quietly for an import.
     *
     * @param  NewInvoice  $invoice  The invoice.
     * @param  bool  $silent  Whether it is the import's.
     */
    private function raising(NewInvoice $invoice, bool $silent): Invoice|Refusal
    {
        $refusal = $this->currencyRefusal(array_map(static fn (PricedLine $line): Money => $line->item->amount, $invoice->lines));
        if ($refusal !== null) {
            return $refusal;
        }

        return $this->database->transaction(function () use ($invoice, $silent): Invoice {
            $this->lock($invoice->payer);
            if ($invoice->originKey !== null) {
                $existing = Invoice::query()->where('origin_key', $invoice->originKey)->first();
                if ($existing !== null) {
                    return $existing;
                }
            }
            $row = $this->create(new Invoice, [
                'payer_person_id' => $invoice->payer->id,
                'kind' => $invoice->kind,
                'origin_key' => $invoice->originKey,
                'reason' => $invoice->reason,
                'currency' => $this->reader->currency(),
                'raised_at' => $this->clock->now(),
                'due_on' => $invoice->dueOn,
                'blocks_registrations' => $invoice->blocksRegistrations,
                'raised_by_person_id' => $invoice->raisedBy?->id,
                'brought_by_import' => $silent,
            ]);
            $lines = [];
            foreach ($invoice->lines as $position => $priced) {
                $line = $this->create(new InvoiceLine, [
                    'invoice_id' => $row->id,
                    'position' => $position,
                    'kind' => $priced->item->kind,
                    'for_record' => $priced->item->forId,
                    'words' => $priced->item->words,
                    'amount' => $priced->beforeTax()->amount,
                    'term_starts_on' => $priced->item->term?->startsOn,
                    'term_ends_on' => $priced->item->term?->endsOn,
                    'tax_class_key' => $priced->item->taxClassKey,
                ]);
                foreach ($priced->adjustments as $order => $change) {
                    $this->create(new InvoiceLinePriceChange, ['invoice_line_id' => $line->id, 'position' => $order, 'amount' => $change->amount->amount, 'reason' => $change->reason, 'rule' => $change->rule]);
                }
                foreach ($priced->taxes as $order => $tax) {
                    $this->create(new InvoiceLineTax, ['invoice_line_id' => $line->id, 'position' => $order, 'name' => $tax->name, 'rate_millionths' => $tax->rateMillionths, 'amount' => $tax->amount->amount]);
                }
                $lines[] = [$line, $priced->total()->amount];
            }
            $charges = array_values(array_map(static fn (array $pair): InvoiceLine => $pair[0], array_filter($lines, static fn (array $pair): bool => $pair[1] > 0)));
            $paidInFull = [];
            foreach ($lines as [$line, $total]) {
                if ($total >= 0) {
                    continue;
                }
                [$spent, $paidByLine] = $this->allocate($charges, -$total, ['from_line_id' => $line->id]);
                $paidInFull = [...$paidInFull, ...$paidByLine];
                if (-$total > $spent) {
                    $this->create(new Credit, ['payer_person_id' => $invoice->payer->id, 'amount' => -$total - $spent, 'currency' => $row->currency, 'reason' => $line->words, 'from_payment_id' => null, 'from_line_id' => $line->id, 'awaiting_decision' => false, 'brought_by_import' => $silent]);
                }
            }
            if (! $silent) {
                $this->runHandlers($row, $paidInFull, null);
                if ($this->reader->view($row)->owed() > 0) {
                    $this->jobs->dispatch(new SendLedgerNotice(LedgerNotices::INVOICE_RAISED, $row->public_id));
                }
            }

            return $row;
        });
    }

    /**
     * Record a payment, quietly for an import, falling back to {@see awaitingDecision()} where a handler
     * throws.
     *
     * @param  NewPayment  $payment  The payment.
     * @param  bool  $silent  Whether it is the import's.
     */
    private function paying(NewPayment $payment, bool $silent): Payment|Refusal
    {
        $refusal = $this->currencyRefusal([$payment->amount]);
        if ($refusal !== null) {
            return $refusal;
        }

        return $this->database->transaction(function () use ($payment, $silent): Payment {
            $this->lock($payment->payer);
            $existing = $this->existingPayment($payment);
            if ($existing !== null) {
                return $existing;
            }
            $invoices = $this->invoicesOf($payment);
            try {
                return $this->database->transaction(fn (): Payment => $this->pay($payment, $invoices, $silent));
            } catch (PaidLineHandlerFailed $failed) {
                $this->log->error('A handler of a paid line threw; the payment is kept as credit awaiting a decision', ['payerPersonId' => $payment->payer->public_id, 'reference' => $payment->reference, 'failure' => $failed->getMessage()]);

                return $this->awaitingDecision($payment);
            }
        });
    }

    /**
     * Write a payment, what it pays and what is left of it, run the handlers of the lines it paid in full,
     * and announce and tell of it unless it is the import's.
     *
     * @param  NewPayment  $payment  The payment.
     * @param  array<int, Invoice>  $invoices  The invoices of its lines, by row key.
     * @param  bool  $silent  Whether it is the import's.
     *
     * @throws PaidLineHandlerFailed When a handler throws.
     */
    private function pay(NewPayment $payment, array $invoices, bool $silent): Payment
    {
        $row = $this->paymentRow($payment, $silent);
        [$paid, $paidInFull] = $this->allocate($payment->lines, $payment->amount->amount, ['payment_id' => $row->id]);
        if ($payment->amount->amount > $paid) {
            $this->create(new Credit, ['payer_person_id' => $payment->payer->id, 'amount' => $payment->amount->amount - $paid, 'currency' => $payment->amount->currency, 'reason' => 'Paid beyond what was owed.', 'from_payment_id' => $row->id, 'from_line_id' => null, 'awaiting_decision' => false, 'brought_by_import' => $silent]);
        }
        if (! $silent) {
            foreach ($invoices as $invoice) {
                $this->runHandlers($invoice, array_values(array_filter($paidInFull, static fn (InvoiceLine $line): bool => $line->invoice_id === $invoice->id)), $row);
            }
            $this->told($row);
        }

        return $row;
    }

    /**
     * Write a payment that pays nothing, and a credit of its whole amount awaiting a decision.
     *
     * @param  NewPayment  $payment  The payment.
     */
    private function awaitingDecision(NewPayment $payment): Payment
    {
        $row = $this->paymentRow($payment, false);
        $this->create(new Credit, ['payer_person_id' => $payment->payer->id, 'amount' => $payment->amount->amount, 'currency' => $payment->amount->currency, 'reason' => 'A payment that could not be applied as it was ordered, awaiting a decision.', 'from_payment_id' => $row->id, 'from_line_id' => null, 'awaiting_decision' => true, 'brought_by_import' => false]);
        $this->told($row);

        return $row;
    }

    /**
     * The payment's row.
     *
     * @param  NewPayment  $payment  The payment.
     * @param  bool  $silent  Whether it is the import's.
     */
    private function paymentRow(NewPayment $payment, bool $silent): Payment
    {
        return $this->create(new Payment, [
            'payer_person_id' => $payment->payer->id,
            'method' => $payment->method,
            'provider' => $payment->providerId,
            'reference' => $payment->reference,
            'amount' => $payment->amount->amount,
            'currency' => $payment->amount->currency,
            'received_on' => $payment->receivedOn,
            'note' => $payment->note,
            'recorded_by_person_id' => $payment->recordedBy?->id,
            'brought_by_import' => $silent,
        ]);
    }

    /**
     * Announce a payment and push the job that tells its payer.
     *
     * @param  Payment  $payment  The payment.
     */
    private function told(Payment $payment): void
    {
        $payer = Person::query()->whereKey($payment->payer_person_id)->first();
        $this->hooks->announce(HookName::PaymentSucceeded, ['paymentId' => $payment->public_id, 'personId' => $payer?->public_id]);
        $this->jobs->dispatch(new SendLedgerNotice(LedgerNotices::PAYMENT_RECEIVED, $payment->public_id));
    }

    /**
     * The payment recorded before with the same reference; null for none.
     *
     * @param  NewPayment  $payment  The payment.
     *
     * @throws \LogicException When the reference names a payment of another payer or another amount.
     */
    private function existingPayment(NewPayment $payment): ?Payment
    {
        $existing = $this->reader->paymentByReference($payment->reference);
        if ($existing !== null && ($existing->payer_person_id !== $payment->payer->id || $existing->amount !== $payment->amount->amount)) {
            throw new \LogicException('A payment\'s reference names one payment, of one payer and one amount.');
        }

        return $existing;
    }

    /**
     * The invoices of a payment's lines, by row key, each checked to be the payer's.
     *
     * @param  NewPayment  $payment  The payment.
     * @return array<int, Invoice>
     *
     * @throws \LogicException When a line is not one of the payer's that charges something.
     */
    private function invoicesOf(NewPayment $payment): array
    {
        $invoices = [];
        foreach ($payment->lines as $line) {
            $invoice = $invoices[$line->invoice_id] ?? Invoice::query()->whereKey($line->invoice_id)->first();
            if ($invoice === null || $invoice->payer_person_id !== $payment->payer->id || $line->amount <= 0) {
                throw new \LogicException('A payment pays only lines of its payer\'s invoices that charge something.');
            }
            $invoices[$invoice->id] = $invoice;
        }

        return $invoices;
    }

    /**
     * Pay lines in turn from one source, up to what each owes.
     *
     * @param  list<InvoiceLine>  $lines  The lines, in order.
     * @param  int  $amount  What the source has to pay, in minor units.
     * @param  array<string, int>  $source  The source's column and row key.
     * @return array{0: int, 1: list<InvoiceLine>} What it paid, and the lines it paid in full.
     */
    private function allocate(array $lines, int $amount, array $source): array
    {
        $paidInFull = [];
        $figures = $this->reader->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines));
        $left = $amount;
        foreach ($lines as $line) {
            $owed = $figures[$line->id]->owed();
            if ($left === 0) {
                break;
            }
            if ($owed === 0) {
                continue;
            }
            $part = min($left, $owed);
            $this->create(new PaymentAllocation, ['invoice_line_id' => $line->id, 'payment_id' => null, 'credit_id' => null, 'from_line_id' => null, ...$source, 'amount' => $part]);
            $left -= $part;
            if ($part === $owed) {
                $paidInFull[] = $line;
            }
        }

        return [$amount - $left, $paidInFull];
    }

    /**
     * Run the handler of each line just paid in full.
     *
     * @param  Invoice  $invoice  Their invoice.
     * @param  list<InvoiceLine>  $lines  The lines.
     * @param  ?Payment  $payment  The payment that finished paying them; null for credit.
     *
     * @throws PaidLineHandlerFailed When a handler throws.
     */
    private function runHandlers(Invoice $invoice, array $lines, ?Payment $payment): void
    {
        foreach ($lines as $line) {
            $handler = $this->handlers->of($line->kind);
            if ($handler === null) {
                continue;
            }
            try {
                $handler->paid(new PaidLine($line, $invoice, $payment));
            } catch (\Throwable $thrown) {
                throw new PaidLineHandlerFailed("The handler of a paid {$line->kind->value} line threw: {$thrown->getMessage()}", 0, $thrown);
            }
        }
    }

    /**
     * What is left of a payment's pay of one line to give back.
     *
     * @param  Payment  $payment  The payment.
     * @param  InvoiceLine  $line  The line.
     */
    private function leftToRefund(Payment $payment, InvoiceLine $line): int
    {
        $paid = (int) PaymentAllocation::query()->where('payment_id', $payment->id)->where('invoice_line_id', $line->id)->sum('amount');
        $refunded = (int) RefundLine::query()->where('invoice_line_id', $line->id)
            ->whereIn('refund_id', Refund::query()->select('id')->where('payment_id', $payment->id))->sum('amount');

        return $paid - $refunded;
    }

    /**
     * Write what a refund gives back of one line: of each tax its share of the amount, rounded half up,
     * and the rest of the line's price.
     *
     * @param  Refund  $refund  The refund.
     * @param  InvoiceLine  $line  The line.
     * @param  int  $amount  What goes back of it, tax included.
     */
    private function refundLine(Refund $refund, InvoiceLine $line, int $amount): void
    {
        $taxes = InvoiceLineTax::query()->where('invoice_line_id', $line->id)->orderBy('position')->get()->all();
        $total = $line->amount + array_sum(array_map(static fn (InvoiceLineTax $tax): int => $tax->amount, $taxes));
        $price = $amount;
        foreach ($taxes as $tax) {
            $back = RefundShares::share($amount, $tax->amount, $total);
            $price -= $back;
            if ($back > 0) {
                $this->create(new RefundLine, ['refund_id' => $refund->id, 'invoice_line_id' => $line->id, 'invoice_line_tax_id' => $tax->id, 'amount' => $back]);
            }
        }
        if ($price > 0) {
            $this->create(new RefundLine, ['refund_id' => $refund->id, 'invoice_line_id' => $line->id, 'invoice_line_tax_id' => null, 'amount' => $price]);
        }
    }

    /**
     * Refuse a payout the payer's credit does not cover.
     *
     * @param  Person  $payer  The payer.
     * @param  Money  $amount  The payout.
     */
    private function creditRefusal(Person $payer, Money $amount): ?Refusal
    {
        $inCredit = $this->reader->balance($payer)->inCredit;
        if ($amount->amount <= $inCredit->amount) {
            return null;
        }
        $words = LedgerAmounts::words($inCredit);

        return new Refusal(RefusalCode::NotEnoughCredit, "That is more than the {$words} this person has in credit.", "The payer has {$inCredit->amount} in credit.", ['amount' => "At most {$inCredit->amount}."]);
    }

    /**
     * Refuse an amount in another currency than the organization's (decision 3 of the plan).
     *
     * @param  list<Money>  $amounts  The amounts.
     */
    private function currencyRefusal(array $amounts): ?Refusal
    {
        $currency = $this->reader->currency();
        foreach ($amounts as $amount) {
            if ($amount->currency !== $currency) {
                return new Refusal(RefusalCode::CurrencyRefused, "Amounts here are in {$currency}.", "An amount is in {$amount->currency}; the organization charges in {$currency}.");
            }
        }

        return null;
    }

    /**
     * Take the payer's lock for the transaction.
     *
     * @param  Person  $payer  The payer.
     *
     * @throws \RuntimeException When another write of their rows holds it past the wait.
     */
    private function lock(Person $payer): void
    {
        if (! $this->locks->takeForTransaction('ledger.payer.'.$payer->id, self::LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another write of this payer\'s ledger rows is taking too long.');
        }
    }

    /**
     * Refuse an import run, which writes only through the import's writer.
     *
     * @throws \LogicException When an import run is acting.
     */
    private function refuseImport(): void
    {
        if ($this->actors->current()?->origin === ActorOrigin::Import) {
            throw new \LogicException('An import run writes the ledger through bringInvoice() and bringPayment() alone.');
        }
    }

    /**
     * Refuse anyone but an import run.
     *
     * @throws \LogicException When anyone else is acting.
     */
    private function requireImport(): void
    {
        if ($this->actors->current()?->origin !== ActorOrigin::Import) {
            throw new \LogicException('Only an import run writes a row marked as the import\'s.');
        }
    }

    /**
     * Save a new row.
     *
     * @template TModel of Invoice|InvoiceLine|InvoiceLinePriceChange|InvoiceLineTax|InvoiceAdjustment|Payment|PaymentAllocation|Credit|Refund|RefundLine|CreditPayoutOrder|CreditPayout
     *
     * @param  TModel  $row  A new model.
     * @param  array<string, mixed>  $values  Its columns.
     * @return TModel
     */
    private function create(object $row, array $values): object
    {
        $row->fill($values);
        $row->save();

        return $row;
    }
}
