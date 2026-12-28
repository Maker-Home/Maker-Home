<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\ActorContext;
use App\Contracts\HookAnnouncer;
use App\Contracts\Ledger\ChargesUnderWay;
use App\Contracts\Ledger\PayableLines;
use App\Contracts\Ledger\RefundsUnderWay;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\ActorOrigin;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerExternalMethod;
use App\Jobs\Ledger\SendLedgerNotice;
use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditPayout;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\Ledger\CreditRelease;
use App\Models\Ledger\CreditVoid;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLinePriceChange;
use App\Models\Ledger\InvoiceLineTax;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Ledger\PaymentVoid;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundCredit;
use App\Models\Ledger\RefundLine;
use App\Models\People\Person;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Payments\PaymentMethods;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Ledger\LedgerSettings;
use App\Support\Ledger\LineFigures;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\NewRefund;
use App\Support\Ledger\PaidLine;
use App\Support\Ledger\PaidLineHandlerFailed;
use App\Support\Ledger\PaidLineShare;
use App\Support\Ledger\PayerNoLongerStands;
use App\Support\Ledger\PricedLine;
use App\Support\Ledger\RefundPart;
use App\Support\Ledger\RefundShares;
use App\Support\Memberships\Money;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The one writer of the ledger (PAY-5, PAY-12, PAY-16, PAY-19, PAY-41, PAY-42, P7): it raises an invoice
 * from priced lines, records a payment and what it pays, records a refund, voids or waives a line, gives and
 * spends credit, orders and confirms a payout of credit, and writes what an import brings, and its voids of
 * an invoice and a payment the source voided or deleted, without a word to anyone.
 *
 * Rows are only added. Every write of one payer's rows takes that payer's ledger lock for its transaction,
 * then reads the payer again under a lock of their row, so two payments never pay the same amount of one
 * line, and a write that meets a merge waits for it and, finding its payer merged away, writes nothing and
 * answers `notFound`. The order of the locks is one, stated in `reference/ledger.md`: a payer's billing
 * lock, the payer's payment-methods lock, every ledger lock, then any row of a person, a membership or a
 * household, each set in the order of the payers' keys, and a transaction asks no lock of a step once it
 * holds a lock of a later step; the row of a plugin a write depends on, read under a shared lock, has no
 * step in this order and is taken as soon as the plugin is known. The same call made twice moves money
 * once: an invoice raised again with the same origin key, a payment or a refund recorded again with the same
 * reference, and a payout confirmed again are each answered with the first. What follows a line paid in
 * full runs in the transaction of the write that leaves it so, under the payer's lock, once per line, and
 * never for a line of an invoice an import brought; a handler that throws leaves no money unrecorded, since
 * a payment is then recorded as a credit of the whole amount awaiting the treasurer's decision (PAY-24),
 * while a write that moves no money is rolled back. Money that went back is always recorded, whole: what
 * the lines and the payment's credit cannot take is kept on the refund as not applied, a line is not voided
 * while a refund of it is on its way, and a charged line gives back no more than it charged, each tax
 * returned to the minor unit (PAY-42, PAY-69). A payment announces `payment.succeeded` and a refund
 * `payment.refunded` where the row is written, each pushing the job that sends its notice; a row an import
 * brings announces nothing, runs no handler and sends nothing (MIG-22, MIG-23), and an invoice an import
 * brought that its source still bills takes no payment recorded by hand and no credit here.
 */
final readonly class Ledger
{
    /** How long a write waits for another write of the same payer's rows, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /** The reason a charge's payer is told where it paid more than the parts of its lines, and no line owed less than its part. */
    private const string BEYOND_PARTS_REASON = 'More was paid than was owed.';

    /** The reason of a credit awaiting a decision that was written with no sentence of its own. */
    private const string AWAITING_REASON = 'A payment that could not be applied as it was ordered, awaiting a decision.';

    /** Why a refund an import brought was made: the source's word, which gives none of its own. */
    public const string GIVEN_BACK_AT_SOURCE = 'Given back at the source';

    /**
     * @param  ConnectionResolverInterface  $connections  The database the rows are in. Its default connection is asked at each call.
     * @param  ActorContext  $actors  Who acts: an import run, or anyone else.
     * @param  LedgerReader  $reader  What the rows come to.
     * @param  PaidLineHandlers  $handlers  What follows a paid line of each type.
     * @param  HookAnnouncer  $hooks  Announces a payment and a refund.
     * @param  Dispatcher  $jobs  Pushes the jobs that send the notices.
     * @param  NamedLock  $locks  Each payer's lock.
     * @param  ClockInterface  $clock  The time an invoice is raised, and a payout order's age.
     * @param  PublicIdGenerator  $ids  The reference of a payment made outside.
     * @param  LoggerInterface  $log  The log.
     * @param  SettingsReader  $settings  How long a payout order can be confirmed in.
     * @param  RefundsUnderWay  $underWay  What refunds on their way hold of a line or a payment's credit.
     * @param  ChargesUnderWay  $charges  Whether a charge on its way pays a line.
     * @param  PayableLines  $payable  Which lines may be paid here now: what released credit is spent on.
     * @param  PayerLegalNames  $legalNames  The payer's legal name each new invoice and payment keeps.
     * @param  KeyColumns  $keyColumns  Writes who did it, the integration key's column once it is there.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ActorContext $actors,
        private LedgerReader $reader,
        private PaidLineHandlers $handlers,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private NamedLock $locks,
        private ClockInterface $clock,
        private PublicIdGenerator $ids,
        private LoggerInterface $log,
        private SettingsReader $settings,
        private RefundsUnderWay $underWay,
        private ChargesUnderWay $charges,
        private PayableLines $payable,
        private PayerLegalNames $legalNames,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * The name of a payer's ledger lock, which every write of their rows and a merge of them takes.
     *
     * @param  int  $payerKey  The payer's row key.
     */
    public static function payerLock(int $payerKey): string
    {
        return 'ledger.payer.'.$payerKey;
    }

    /**
     * Raise an invoice from priced lines (PAY-5, PAY-19, INT-10). Its lines that give back are spent on
     * its other lines at once, the rest of them kept as credit to the payer. A line priced at nothing, and
     * one they pay in full, is paid in full and runs its handler.
     *
     * @param  NewInvoice  $invoice  The invoice.
     * @return Invoice|Refusal A refusal with code `currencyRefused` for a line in another currency than the
     *                         organization's, `notFound` for a payer merged into another person, and for a
     *                         line that gives back part of a line already charged, `refundUnderWay` while a
     *                         refund of that line is on its way at a payment company, or `refundTooLarge`
     *                         for more than that line still stands at (PAY-42, PAY-16). One raised before
     *                         with the same origin key is answered as it is.
     *
     * @throws \LogicException When an import run calls it, the invoice carries a moment it was raised at a
     *                         source, the origin key names another payer's invoice, or a line names a line to
     *                         give back part of that is not on file.
     * @throws PaidLineHandlerFailed When the handler of a line priced at nothing throws.
     */
    public function raise(NewInvoice $invoice): Invoice|Refusal
    {
        $this->refuseImport();
        if ($invoice->raisedAt !== null) {
            throw new \LogicException('Only an invoice an import brings carries the moment it was raised at its source.');
        }

        return $this->raising($invoice, false);
    }

    /**
     * Record a payment and what it pays (PAY-5, PAY-12, PAY-16): each line in turn, up to what it owes,
     * the rest kept as credit to the payer. A payment whose rest awaits a decision (PAY-24) pays each line up
     * to the least of its part and what it owes, and keeps the rest as a credit awaiting a decision, whose
     * reason names the first line that took less than its part. Each line it pays in full runs its handler;
     * where one throws, the payment is recorded whole as a credit awaiting a decision, whose reason names
     * the line that could not be completed, or, for a payment that asks it, nothing is written and the
     * failure is thrown on.
     *
     * @param  NewPayment  $payment  The payment.
     * @return Payment|Refusal A refusal with code `currencyRefused` for an amount in another currency than
     *                         the organization's, or `notFound` for a payer merged into another person
     *                         while it was on its way, whose rows were moved: the caller records it again
     *                         for the person kept. One recorded before with the same reference is answered
     *                         as it is.
     *
     * @throws \LogicException When an import run calls it, a reference is used again for another payment,
     *                         or a line is not one the payer owes on.
     * @throws PaidLineHandlerFailed When a handler throws and the payment asks it thrown on: nothing is written.
     */
    public function recordPayment(NewPayment $payment): Payment|Refusal
    {
        $this->refuseImport();

        return $this->paying($payment, false);
    }

    /**
     * Record a payment without any handler: the payment, paying nothing, and a
     * credit to the payer of its whole amount, awaiting the treasurer's decision. The charger calls it for a
     * purchase that could not be placed, with the purchase's own reason (PAY-24): then it sends no receipt,
     * since nothing was applied, and pushes the job of `payment.unapplied`, which tells the payer why. One
     * recorded with no reason keeps the ledger's own sentence and announces and tells as any payment does.
     *
     * @param  NewPayment  $payment  The payment; its lines are not paid.
     * @param  ?string  $reason  The sentence the payer is told of why nothing could be given for it, kept as
     *                           the credit's reason; null for none, so the payer is told nothing of it.
     * @return Payment|Refusal A refusal with code `currencyRefused` for an amount in another currency, or
     *                         `notFound` for a payer merged into another person. One recorded before with
     *                         the same reference, this way or by {@see recordPayment()}, is answered as it
     *                         is, and nothing is written.
     *
     * @throws \LogicException When an import run calls it, or a reference is used again for another payment.
     */
    public function recordAwaitingDecision(NewPayment $payment, ?string $reason = null): Payment|Refusal
    {
        $this->refuseImport();
        $refusal = $this->currencyRefusal([$payment->amount]);
        if ($refusal !== null) {
            return $refusal;
        }

        try {
            return $this->connections->connection()->transaction(function () use ($payment, $reason): Payment {
                $this->lock($payment->payer);
                $existing = $this->existingPayment($payment);

                return $existing ?? $this->awaitingDecision($payment, $reason ?? self::AWAITING_REASON, $reason !== null);
            });
        } catch (PayerNoLongerStands) {
            return StandardRefusals::notFound();
        }
    }

    /**
     * Record a payment made outside the system against an invoice (PAY-12): cash, a check or a bank
     * transfer, recorded by an admin, paying the invoice's lines in their order, what it pays beyond what
     * is owed kept as credit.
     *
     * @param  Invoice  $invoice  The invoice it pays.
     * @param  Money  $amount  How much.
     * @param  LedgerExternalMethod  $method  How.
     * @param  string  $receivedOn  The day it was received, `Y-m-d`.
     * @param  ?string  $note  A note.
     * @param  ActedBy  $recordedBy  Who records it: the admin, or the integration key that calls alone;
     *                               the system for its own.
     * @return Payment|Refusal A refusal with code `inChargeElsewhere` for an invoice an import brought that
     *                         its source still bills ({@see LedgerReader::billedAtSource()}), `nothingOwed`
     *                         for an invoice nothing is owed on, `currencyRefused` for an amount in another
     *                         currency, or `notFound` for a payer merged into another person while it was on
     *                         its way.
     *
     * @throws \LogicException When an import run calls it, or the invoice's payer is not on file.
     */
    public function recordExternalPayment(Invoice $invoice, Money $amount, LedgerExternalMethod $method, string $receivedOn, ?string $note, ActedBy $recordedBy): Payment|Refusal
    {
        $this->refuseImport();
        $refusal = $this->currencyRefusal([$amount]);
        if ($refusal !== null) {
            return $refusal;
        }
        // Who pays it now: a household's invoice is paid by the household's present payer (MEM-2).
        $payer = Person::query()->whereKey($invoice->presentPayerKey())->first();
        if ($payer === null) {
            throw new \LogicException('An invoice\'s payer is always on file.');
        }

        try {
            return $this->connections->connection()->transaction(function () use ($invoice, $payer, $amount, $method, $receivedOn, $note, $recordedBy): Payment|Refusal {
                // Read again under the lock: a change of the household's payer takes this lock before it
                // commits, so what is read now stands until the payment is written (MEM-2). Every payer's
                // ledger lock comes before their rows, as every write takes them.
                $locked = [$payer->id];
                $this->takeLedgerLock($payer->id);
                while (($owing = $invoice->presentPayerKey()) !== $payer->id) {
                    $payer = Person::query()->whereKey($owing)->first() ?? throw new \LogicException('An invoice\'s payer is always on file.');
                    $locked[] = $payer->id;
                    $this->takeLedgerLock($payer->id);
                }
                foreach ($locked as $key) {
                    $this->standing($key);
                }
                if ($this->reader->billedAtSource($invoice)) {
                    return self::billedAtSourceRefusal();
                }
                if ($this->reader->view($invoice)->owed() === 0) {
                    return new Refusal(RefusalCode::NothingOwed, 'Nothing is owed on this invoice, so there is nothing to pay.', 'The invoice owes nothing; a payment beyond what is owed is recorded only against an invoice that owes something.');
                }
                $payment = new NewPayment($payer, $amount, $method->paymentMethod(), 'outside.'.$this->ids->next()->value, $receivedOn, $this->charging($invoice), note: $note, recordedBy: $recordedBy->person, recordedByKey: $recordedBy->key);

                return $this->paying($payment, false);
            });
        } catch (PayerNoLongerStands) {
            return StandardRefusals::notFound();
        }
    }

    /**
     * Record a refund of a payment (PAY-10, PAY-41, PAY-69): what goes back of each line, split between the
     * line's price and each of its taxes in the shares they hold of the line's total, the rounding left on
     * the price; and what it takes back of the credit the payment left, the oldest credit first, a row for
     * each. It moves no paid-through day and changes what is owed on no line (PAY-10).
     *
     * @param  NewRefund  $refund  The refund.
     * @return Refund|Refusal A refusal with code `refundTooLarge` where a line is given back more than the
     *                        payment paid of it and earlier refunds and voids left, or more is taken of
     *                        credit than the payment left and is still unspent, or `notFound` for a payer
     *                        merged into another person while it was on its way. One recorded before with
     *                        the same reference is answered as it is.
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

        try {
            return $this->connections->connection()->transaction(function () use ($refund, $payer): Refund|Refusal {
                // Every payer of each line it gives back of, then every ledger lock, in key order, as a void
                // and a change of plan take them, so none of them gives the same money back meanwhile.
                $this->lockPayersOf(array_map(static fn (RefundPart $part): InvoiceLine => $part->line, $refund->parts), [$payer->id]);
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
                        return new Refusal(RefusalCode::RefundTooLarge, 'That is more than is left of the payment to refund.', "The line {$part->line->public_id} has {$left} left of this payment to give back.");
                    }
                }
                $credits = $this->creditLeftOf($refund->payment);
                $inCredit = array_sum($credits);
                if ($refund->fromCredit > $inCredit) {
                    return new Refusal(RefusalCode::RefundTooLarge, 'That is more than is left of the payment to refund.', "The payment has {$inCredit} left as credit to give back.");
                }
                $row = $this->refundRow($refund->payment, $refund->reference, $refund->reason, ActedBy::personOrSystem($refund->madeBy), null, 0, null);
                foreach ($refund->parts as $part) {
                    $this->refundLine($row, $part->line, new Money($part->amount, $refund->payment->currency));
                }
                $this->takeCredit($row, $credits, $refund->fromCredit);
                $this->refunded($row, $refund->payment, $payer, true);

                return $row;
            });
        } catch (PayerNoLongerStands) {
            return StandardRefusals::notFound();
        }
    }

    /**
     * Record money of a payment that has already gone back (PAY-10, PAY-11): a refund the payment company
     * made, one ordered here that went back, a lost dispute, or one an admin records by hand. The money is
     * gone, so it is always recorded, whole: the amount is applied to the parts named where their lines
     * still take them, then to what is left of the lines the payment paid, in the order it paid them, then
     * to the credit the payment left, the oldest first, and what none of them can take is kept on the
     * refund as an amount not applied, logged at error once. Where it is asked, the credit is taken before
     * the lines, as for a payment recorded by mistake. A credit it names, as the refund of a move down made
     * now names the credit the change left, is taken before all of them. It moves no paid-through day and changes what is
     * owed on no line (PAY-10). It announces `payment.refunded`, and tells the payer unless it answers a
     * dispute, which the payer began, or is a refund made at once that the payer was told of already.
     *
     * @param  Payment  $payment  The payment it gave back of.
     * @param  string  $reference  The system's own reference for it, unique: the same refund recorded again is the first one.
     * @param  string  $reason  Why.
     * @param  int  $amount  What went back, in minor units of the payment's currency, above nothing.
     * @param  ?list<RefundPart>  $parts  What went back of each line as it was ordered; null for none named.
     * @param  ?int  $disputeKey  The row key of the dispute it answers; null for none.
     * @param  ?ActedBy  $by  Who made or recorded it: the admin, the integration key, or the system, named
     *                        by every caller in words; null only because the parameters before it may be
     *                        left out, and refused.
     * @param  bool  $creditFirst  Whether the credit the payment left is taken before its lines.
     * @param  ?int  $creditUpTo  The most taken first of the credit the payment left, the oldest first, where
     *                            the credit is taken first: what an order that named no lines took of the
     *                            credit awaiting a decision (PAY-10, PAY-24); null for all of it.
     * @param  ?string  $givenBackOn  The day it went back, `Y-m-d`, where an admin recorded it by hand.
     * @param  ?Credit  $credit  A credit of the payer the refund pays out, which it takes first, before
     *                           anything else, as what is left of it, what a refund on its way holds of it
     *                           included: the credit a move down made now left (PAY-41), or the payment's own
     *                           credit awaiting a decision (PAY-24); null for none.
     * @param  bool  $tell  Whether the payer is told by `refund.made`; false for a refund made at once of what
     *                      a payment could not apply, of which `payment.unapplied` told them (PAY-24).
     * @return Refund|Refusal A refusal with code `notFound` for a payer merged into another person while it
     *                        was on its way, and no other. One recorded before with the same reference is
     *                        answered as it is.
     *
     * @throws \LogicException When an import run calls it, who made it is not named, the amount is not above
     *                         nothing, the payment's payer is not on file, the reference names a refund of
     *                         another payment, or the credit named is another payer's.
     */
    public function refundAsMade(Payment $payment, string $reference, string $reason, int $amount, ?array $parts = null, ?int $disputeKey = null, ?ActedBy $by = null, bool $creditFirst = false, ?string $givenBackOn = null, ?Credit $credit = null, ?int $creditUpTo = null, bool $tell = true): Refund|Refusal
    {
        $this->refuseImport();
        if ($by === null) {
            throw new \LogicException('A refund names who made it: a person, a key, or the system.');
        }
        if ($amount <= 0) {
            throw new \LogicException('Money that went back is above nothing.');
        }
        $payer = Person::query()->whereKey($payment->payer_person_id)->first();
        if ($payer === null) {
            throw new \LogicException('A payment\'s payer is always on file.');
        }

        try {
            return $this->connections->connection()->transaction(function () use ($payment, $payer, $reference, $reason, $amount, $parts, $disputeKey, $by, $creditFirst, $givenBackOn, $credit, $creditUpTo, $tell): Refund {
                [$row, $made] = $this->givingBack($payment, $payer, $reference, $reason, $amount, $parts, $disputeKey, $by, $creditFirst, $givenBackOn, $credit, $creditUpTo, false);
                if ($made) {
                    $this->refunded($row, $payment, $payer, $disputeKey === null && $tell);
                }

                return $row;
            });
        } catch (PayerNoLongerStands) {
            return StandardRefusals::notFound();
        }
    }

    /**
     * Write a refund an import brings (MIG-2, MIG-22, MIG-23, R498): what the source says a refund of it
     * gave back of a payment the import brought, written as {@see refundAsMade()} writes one, its lines
     * taken in the order the payment paid them, then the credit it left, marked as brought by the import,
     * dated the source's day and given the reason that it was given back at the source. It announces
     * nothing, tells nobody and moves no paid-through day. Brought again with the same reference, it is
     * answered as it is and nothing is written.
     *
     * @param  Payment  $payment  The payment it gave back of, which an import brought.
     * @param  string  $reference  The import's own reference for it, unique: the source's refund and this payment together.
     * @param  int  $amount  What it gave back of this payment, in minor units of its currency, above nothing.
     * @param  string  $givenBackOn  The day the source says it gave it back, `Y-m-d`.
     * @return Refund|Refusal A refusal with code `notFound` for a payer merged into another person, and no other.
     *
     * @throws \LogicException When anyone but an import run calls it, the amount is not above nothing, the
     *                         payment is not one an import brought, its payer is not on file, or the
     *                         reference names a refund of another payment.
     */
    public function bringRefund(Payment $payment, string $reference, int $amount, string $givenBackOn): Refund|Refusal
    {
        $this->requireImport();
        if ($amount <= 0) {
            throw new \LogicException('Money that went back is above nothing.');
        }
        if (! $payment->brought_by_import) {
            throw new \LogicException('An import brings a refund only of a payment it brought.');
        }
        $payer = Person::query()->whereKey($payment->payer_person_id)->first();
        if ($payer === null) {
            throw new \LogicException('A payment\'s payer is always on file.');
        }

        try {
            return $this->connections->connection()->transaction(fn (): Refund => $this->givingBack($payment, $payer, $reference, self::GIVEN_BACK_AT_SOURCE, $amount, null, null, ActedBy::system(), false, $givenBackOn, null, null, true)[0]);
        } catch (PayerNoLongerStands) {
            return StandardRefusals::notFound();
        }
    }

    /**
     * Write the rows of money of a payment that has gone back, as {@see refundAsMade()} says, inside the
     * caller's transaction, announcing nothing: the refund, what it took of each line and of each credit,
     * and what nothing could take. One recorded before with the same reference is answered as it is.
     *
     * @param  Payment  $payment  The payment.
     * @param  Person  $payer  Its payer.
     * @param  string  $reference  The refund's reference.
     * @param  string  $reason  Why.
     * @param  int  $amount  What went back, above nothing.
     * @param  ?list<RefundPart>  $parts  What went back of each line as it was ordered; null for none named.
     * @param  ?int  $disputeKey  The dispute it answers; null for none.
     * @param  ActedBy  $by  Who made or recorded it.
     * @param  bool  $creditFirst  Whether the credit the payment left is taken before its lines.
     * @param  ?string  $givenBackOn  The day it went back, when recorded by hand or brought.
     * @param  ?Credit  $credit  A credit of the payer it pays out, taken first; null for none.
     * @param  ?int  $creditUpTo  The most taken first of the payment's credit; null for all of it.
     * @param  bool  $brought  Whether an import brings it.
     * @return array{0: Refund, 1: bool} The refund, and whether it was written now.
     *
     * @throws PayerNoLongerStands When a payer was merged into another person.
     * @throws \LogicException When the reference names a refund of another payment, or the credit named is another payer's.
     */
    private function givingBack(Payment $payment, Person $payer, string $reference, string $reason, int $amount, ?array $parts, ?int $disputeKey, ActedBy $by, bool $creditFirst, ?string $givenBackOn, ?Credit $credit, ?int $creditUpTo, bool $brought): array
    {
        // Every payer of each line the payment paid, then every ledger lock, in key order, as a void and
        // a change of plan take them, so none of them gives the same money back meanwhile.
        $this->lockPayersOf([...array_map(static fn (RefundPart $part): InvoiceLine => $part->line, $parts ?? []), ...array_map(static fn (PaidLineShare $share): InvoiceLine => $share->line, $this->reader->paymentView($payment)->paid)], [$payer->id]);
        $existing = Refund::query()->where('reference', $reference)->first();
        if ($existing !== null) {
            if ($existing->payment_id !== $payment->id) {
                throw new \LogicException('A refund\'s reference names one refund of one payment.');
            }

            return [$existing, false];
        }
        if ($credit !== null && $credit->payer_person_id !== $payer->id) {
            throw new \LogicException('A refund pays out a credit of its own payment\'s payer.');
        }
        $credits = $this->creditLeftOf($payment);
        $rest = $amount;
        $fromCredit = 0;
        $take = static function (int $room) use (&$rest): int {
            $part = max(0, min($room, $rest));
            $rest -= $part;

            return $part;
        };
        $named = [];
        if ($credit !== null) {
            $own = $credits[$credit->id] ?? 0;
            unset($credits[$credit->id]);
            foreach ($this->reader->creditsToSpend($payer, keepHeld: true) as ['credit' => $spendable, 'left' => $room]) {
                if ($spendable->id === $credit->id) {
                    $named[$credit->id] = $take($room);
                }
            }
            // The payment's own credit awaiting a decision is not one to spend, and is taken as it is left.
            if (! isset($named[$credit->id]) && $own > 0) {
                $named[$credit->id] = $take($own);
            }
        }
        if ($creditFirst) {
            $fromCredit += $take(min(array_sum($credits), $creditUpTo ?? PHP_INT_MAX));
        }
        [$lines, $back] = [[], []];
        foreach ($parts ?? [] as $part) {
            $lines[$part->line->id] = $part->line;
            $back[$part->line->id] = ($back[$part->line->id] ?? 0) + $take(min($part->amount, $this->leftToRefund($payment, $part->line) - ($back[$part->line->id] ?? 0)));
        }
        foreach ($this->reader->paymentView($payment)->paid as $share) {
            $line = $share->line;
            $lines[$line->id] = $line;
            $back[$line->id] = ($back[$line->id] ?? 0) + $take($this->leftToRefund($payment, $line) - ($back[$line->id] ?? 0));
        }
        if (! $creditFirst) {
            $fromCredit += $take(array_sum($credits));
        }
        $row = $this->refundRow($payment, $reference, $reason, $by, $disputeKey, $rest, $givenBackOn, $brought);
        $this->takeCredit($row, $named, array_sum($named));
        foreach ($back as $lineKey => $part) {
            if ($part > 0) {
                $this->refundLine($row, $lines[$lineKey], new Money($part, $payment->currency));
            }
        }
        $this->takeCredit($row, $credits, $fromCredit);
        if ($credit !== null && array_sum($named) < $amount) {
            $this->log->error('Money went back that pays out a credit, and less of the credit was left than went back: the rest is taken from the payment\'s lines and credit', ['paymentId' => $payment->public_id, 'refundId' => $row->public_id, 'creditId' => $credit->public_id, 'fromCredit' => array_sum($named), 'amount' => $amount]);
        }
        if ($rest > 0) {
            $this->log->error('Money went back of a payment that its lines and its credit could not take, and is kept on the refund as not applied', ['paymentId' => $payment->public_id, 'refundId' => $row->public_id, 'unapplied' => $rest]);
        }

        return [$row, true];
    }

    /**
     * Record by hand money of a payment that went back outside the system and that no report brought
     * (PAY-10, PAY-12): cash handed back, a refund made in the payment company's own pages, or a chargeback.
     * What the payment left as credit is given back first, then what it paid of its lines, so a payment
     * recorded by mistake is undone with nothing left to spend; what neither can take is kept as not
     * applied ({@see refundAsMade()}).
     *
     * @param  Payment  $payment  The payment.
     * @param  Money  $amount  What went back, above nothing.
     * @param  string  $givenBackOn  The day it went back, `Y-m-d`.
     * @param  string  $reason  Why.
     * @param  ?int  $disputeKey  The row key of the dispute it answers; null for none.
     * @param  ActedBy  $by  Who records it: the admin, or the integration key that calls alone; the system
     *                       for its own.
     * @param  ?list<array{lineId: string, amount: int}>  $lines  What went back of each line named, by the
     *                                                            line's public id, adding up to the amount:
     *                                                            it comes off those lines and no other, and
     *                                                            none of the credit; null for the credit
     *                                                            first, then the lines.
     * @return Refund|Refusal A refusal with code `currencyRefused` for an amount in another currency than
     *                        the payment's, `refundTooLarge` for more than the payment less what its
     *                        refunds gave back or more than is left of a line named, `unknownReference`
     *                        for a line named that the payment did not pay, or `notFound` for a payer
     *                        merged into another person while it was on its way.
     *
     * @throws \LogicException When an import run calls it, the amount is not above nothing, the lines named
     *                         do not add up to it, or the payment's payer is not on file.
     */
    public function recordExternalRefund(Payment $payment, Money $amount, string $givenBackOn, string $reason, ?int $disputeKey, ActedBy $by, ?array $lines = null): Refund|Refusal
    {
        if ($lines !== null && array_sum(array_map(static fn (array $line): int => $line['amount'], $lines)) !== $amount->amount) {
            throw new \LogicException('The lines a refund names add up to its amount.');
        }
        $this->refuseImport();
        if ($amount->amount <= 0) {
            throw new \LogicException('Money that went back is above nothing.');
        }
        if ($amount->currency !== $payment->currency) {
            return new Refusal(RefusalCode::CurrencyRefused, "A refund of this payment is in {$payment->currency}.", 'A refund is in the currency of the payment it gives back of.', ['amount.currency' => "The payment's currency is {$payment->currency}."]);
        }
        $payer = Person::query()->whereKey($payment->payer_person_id)->first();
        if ($payer === null) {
            throw new \LogicException('A payment\'s payer is always on file.');
        }

        try {
            return $this->connections->connection()->transaction(function () use ($payment, $payer, $amount, $givenBackOn, $reason, $disputeKey, $by, $lines): Refund|Refusal {
                $paid = array_map(static fn (PaidLineShare $share): InvoiceLine => $share->line, $this->reader->paymentView($payment)->paid);
                // With lines named, every payer of the payment's lines too, as the refund itself takes them,
                // so what is left of each line is read where no void or refund of it can overlap.
                $lines === null ? $this->lock($payer) : $this->lockPayersOf($paid, [$payer->id]);
                $left = $payment->amount - $this->reader->paymentView($payment)->refunded();
                if ($amount->amount > $left) {
                    $words = LedgerAmounts::words(new Money(max(0, $left), $payment->currency));

                    return new Refusal(RefusalCode::RefundTooLarge, "Only {$words} of this payment has not already been refunded.", "The payment less what its refunds gave back is {$left}.", ['amount' => 'At most '.max(0, $left).'.']);
                }
                $parts = $lines === null ? null : $this->namedRefundParts($payment, $paid, $lines);
                if ($parts instanceof Refusal) {
                    return $parts;
                }

                return $this->refundAsMade($payment, 'outside.'.$this->ids->next()->value, $reason, $amount->amount, $parts, $disputeKey, $by, creditFirst: $lines === null, givenBackOn: $givenBackOn);
            });
        } catch (PayerNoLongerStands) {
            return StandardRefusals::notFound();
        }
    }

    /**
     * Release the credit a payment left awaiting a decision, as credit its payer may spend (PAY-41): a row
     * that names the credit, why and the admin. A credit is released once; one with nothing awaiting is
     * left as it stands. It takes the payer's payment-methods lock, then their ledger lock. In the same
     * transaction the credit released comes off what the payer already owes ({@see spendReleased()}), so a term left unpaid is paid by it at once and its case is recovered
     * as a payment would recover it.
     *
     * @param  Payment  $payment  The payment whose credit awaits a decision.
     * @param  string  $reason  Why.
     * @param  ActedBy  $by  The admin or the integration key who releases it.
     * @return CreditRelease|Refusal|null The release; null where nothing of the payment awaits a decision,
     *                                    which writes nothing. A refusal with code `refundUnderWay` while a
     *                                    refund of its credit is on its way at a payment company, or
     *                                    `notFound` for a payer merged into another person while it was on
     *                                    its way.
     *
     * @throws \LogicException When an import run calls it, or the payment's payer is not on file.
     */
    public function releaseCredit(Payment $payment, string $reason, ActedBy $by): CreditRelease|Refusal|null
    {
        $this->refuseImport();
        $payer = Person::query()->whereKey($payment->payer_person_id)->first();
        if ($payer === null) {
            throw new \LogicException('A payment\'s payer is always on file.');
        }

        try {
            return $this->connections->connection()->transaction(function () use ($payment, $payer, $reason, $by): CreditRelease|Refusal|null {
                // The payer's payment-methods lock before their ledger lock, the one order (see the class's
                // comment): the credit is spent on lines a charge may be ordered for, so an order of one
                // waits for the release, or the release finds the order's charge on its way.
                $this->lockToCharge($payer->id);
                $this->lock($payer);
                $awaiting = array_values(array_filter($this->reader->creditsOf($payment), static fn (array $credit): bool => $credit['awaiting']));
                if ($awaiting === []) {
                    return null;
                }
                if ($this->underWay->getCreditHeld($payment) > 0) {
                    return new Refusal(RefusalCode::RefundUnderWay, 'A refund of this payment is on its way at the payment company, so its credit is not released now. Decide once the refund is settled.', 'A refund confirmed and not yet settled holds part of the credit awaiting a decision.');
                }
                $release = $this->create(new CreditRelease, ['credit_id' => $awaiting[0]['credit']->id, 'reason' => $reason, ...$this->keyColumns->columns($by, 'credit_releases', 'released')]);
                $this->log->info('A credit awaiting a decision was released for its payer to spend', ['paymentId' => $payment->public_id, 'releaseId' => $release->public_id]);
                $this->spendReleased($payer, $awaiting[0]['left']);

                return $release;
            });
        } catch (PayerNoLongerStands) {
            return StandardRefusals::notFound();
        }
    }

    /**
     * Spend credit just released on what its payer already owes, under the payer's ledger lock the release
     * holds (PAY-41): the credit comes off their dues automatically. The invoices that still owe something
     * are taken the one due first first, each by {@see spendCredit()}, until the amount released is spent or
     * nothing is left owing. Only a line that may be paid here now is paid ({@see PayableLines}): one for a
     * term that has ended (PAY-29), one another system bills and one in another currency are left as they
     * stand, as every other payer of an older line leaves them. A line a charge on its way pays is left to
     * that charge. An invoice the spend leaves paid in full sends its
     * receipt, paid with credit ({@see tellPaidWithCredit()}).
     *
     * @param  Person  $payer  The payer, whose ledger lock the caller holds.
     * @param  int  $amount  What was released, in minor units: the most spent.
     */
    private function spendReleased(Person $payer, int $amount): void
    {
        $left = $amount;
        foreach ($this->reader->owingInvoicesOf($payer) as $invoice) {
            if ($left <= 0) {
                return;
            }
            $lines = array_values(array_filter($this->payable->listPayable($this->charging($invoice)), fn (InvoiceLine $line): bool => ! $this->charges->hasChargeForAny([$line])));
            if ($lines === []) {
                continue;
            }
            $spent = $this->spendCredit($invoice, $left, null, array_map(static fn (InvoiceLine $line): int => $line->id, $lines));
            if ($spent instanceof Refusal || $spent === 0) {
                continue;
            }
            $left -= $spent;
            if ($this->reader->view($invoice)->owed() === 0) {
                $this->tellPaidWithCredit($invoice);
            }
        }
    }

    /**
     * Void or waive part or all of what a line charges (PAY-5, P7): a row of its own that names the line.
     *
     * Waiving an amount forgives what is owed, and the payer keeps what the line was for: an amount waived
     * that brings what is owed to nothing leaves the line paid in full and runs its handler, whether or not
     * anything was paid of it. A void takes the line, or part of it, back, and is never held to what is
     * owed: what was paid of the line beyond what it then stands at comes back to the payer as credit, a
     * row for each payment, line that gives back or credit that paid it, each naming the line. A void of
     * part that leaves what was paid covering the line leaves it paid in full and runs its handler; a void
     * of the whole line makes it void, runs no handler, and undoes nothing a handler did.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  InvoiceLine  $line  One of its lines.
     * @param  LedgerAdjustmentType  $type  A void, or an amount waived.
     * @param  int  $amount  How much of what the line charges, in minor units, above nothing.
     * @param  string  $reason  Why.
     * @param  ActedBy  $madeBy  The admin or the integration key who makes it, or the system.
     * @return InvoiceAdjustment|Refusal A refusal with code `nothingOwed` for waiving more than the line
     *                                   owes (what was paid is given back by a refund or a void), a void of
     *                                   more than is left of the line, a line that gives back or one void
     *                                   already; `refundUnderWay` for a void of a line while a refund of it is
     *                                   on its way at a payment company, which might give the same money back
     *                                   twice; or `notFound` for a payer merged into another person while it
     *                                   was on its way.
     *
     * @throws \LogicException When an import run calls it, the line is not the invoice's or the amount is
     *                         not above nothing.
     * @throws PaidLineHandlerFailed When the handler of the line it leaves paid in full throws: nothing is written.
     */
    public function adjust(Invoice $invoice, InvoiceLine $line, LedgerAdjustmentType $type, int $amount, string $reason, ActedBy $madeBy): InvoiceAdjustment|Refusal
    {
        if ($amount <= 0) {
            throw new \LogicException('An adjustment takes an amount above nothing off a line of its own invoice.');
        }

        return $this->adjusting($invoice, $line, $type, static fn (): int => $amount, $reason, $madeBy) ?? throw new \LogicException('An amount asked is always written or refused.');
    }

    /**
     * Void what is left of a line while it still owes something, as {@see adjust()} voids it, deciding under
     * the locks of the line's payers, from the figures read there (PAY-29, PAY-16): so a payment that lands
     * just before is seen, and a line paid in full meanwhile is not voided. What is left is what voids and
     * the later lines that give back part of it have not taken; what was paid of it comes back as credit.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  InvoiceLine  $line  One of its lines.
     * @param  string  $reason  Why.
     * @param  ?\Closure(): bool  $stillVoid  Asked under the locks, once the line is seen to owe something:
     *                                        false where the void should wait after all.
     * @return InvoiceAdjustment|Refusal|null Null where nothing is owed of the line now, or `stillVoid` said
     *                                        to wait, and nothing is written; a refusal as {@see adjust()}'s.
     *
     * @throws \LogicException When an import run calls it, or the line is not the invoice's.
     */
    public function voidWhileOwed(Invoice $invoice, InvoiceLine $line, string $reason, ?\Closure $stillVoid = null): InvoiceAdjustment|Refusal|null
    {
        return $this->adjusting($invoice, $line, LedgerAdjustmentType::Void, static function (LineFigures $figures) use ($stillVoid): ?int {
            $left = $figures->total - $figures->voided - $figures->credited;
            if ($figures->void || $figures->owed() <= 0 || $left <= 0 || ($stillVoid !== null && ! $stillVoid())) {
                return null;
            }

            return $left;
        }, $reason, ActedBy::system());
    }

    /**
     * Give back as credit to spend what one source paid of a line (EVT-7, PAY-10, PAY-5),
     * where the money cannot go back to the method that paid: a person's own cancel of a registration paid in
     * cash, and a refund the payment company failed. It writes a void of exactly the amount on the line and a
     * credit of the same amount to who paid it, a row that names the line and the source as a void's giving
     * back names them: a payment's to the payment's payer, naming the payment, and credit spent to the payer
     * whose credit it was. Nothing else is given back, and what follows a paid line is not undone. Written under
     * the lock of every payer of the line, as an adjustment takes them. What the source has left on the line
     * is what it paid of it, less what refunds of it, voids and earlier credits gave back of that, and, of a
     * payment, what a refund of it on its way holds; a refund of another payment of the line on its way holds
     * nothing back here, since the amount is this source's own.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  InvoiceLine  $line  One of its lines.
     * @param  int  $amount  How much, in minor units, above nothing.
     * @param  Payment|Credit  $from  The payment that paid it, or a credit of the payer whose credit was spent on it.
     * @param  string  $reason  Why, kept on the void and on the credit.
     * @param  ActedBy  $by  Who makes the void: the admin, the integration key, or the system.
     * @return InvoiceAdjustment|Refusal The void. A refusal with code `nothingOwed` for more than the source
     *                                   has left on the line, more than is left of the line to void, or a line
     *                                   that gives back or is void already; or `notFound` for a payer merged
     *                                   into another person while it was on its way.
     *
     * @throws \LogicException When an import run calls it, the line is not the invoice's, the amount is not
     *                         above nothing, or the invoice's payer is not on file.
     * @throws PaidLineHandlerFailed When the handler of the line it leaves paid in full throws: nothing is written.
     */
    public function creditBack(Invoice $invoice, InvoiceLine $line, int $amount, Payment|Credit $from, string $reason, ActedBy $by): InvoiceAdjustment|Refusal
    {
        $this->refuseImport();
        if ($amount <= 0 || $line->invoice_id !== $invoice->id) {
            throw new \LogicException('A credit given back takes an amount above nothing off a line of its own invoice.');
        }
        $payer = Person::query()->whereKey($invoice->payer_person_id)->first();
        if ($payer === null) {
            throw new \LogicException('An invoice\'s payer is always on file.');
        }

        try {
            return $this->connections->connection()->transaction(function () use ($invoice, $line, $amount, $from, $reason, $by, $payer): InvoiceAdjustment|Refusal {
                $this->lockPayersOf([$line], [$payer->id]);
                $figures = $this->reader->figures([$line->id])[$line->id];
                $refusal = $this->adjustmentRefusal($figures, LedgerAdjustmentType::Void, $amount, $invoice->currency);
                if ($refusal !== null) {
                    return $refusal;
                }
                if ($from instanceof Payment) {
                    $to = $from->payer_person_id;
                    $left = $this->leftToRefund($from, $line) - $this->underWay->getHeldForPayment($from, $line);
                } else {
                    // Credit spent is counted by whose credit it was, as a void gives it back.
                    $to = $from->payer_person_id;
                    $theirs = Credit::query()->select('id')->where('payer_person_id', $to);
                    $spent = (int) PaymentAllocation::query()->where('invoice_line_id', $line->id)->whereIn('credit_id', $theirs)->sum('amount');
                    $given = (int) Credit::query()->where('given_back_of_line_id', $line->id)->where('payer_person_id', $to)->whereNull('from_payment_id')->whereNull('from_line_id')->sum('amount');
                    $left = min($spent - $given, $figures->standing());
                }
                if ($amount > $left) {
                    $words = LedgerAmounts::words(new Money(max(0, $left), $invoice->currency));

                    return new Refusal(RefusalCode::NothingOwed, "Only {$words} of what was paid of that line is left to give back as credit.", "The source has {$left} left on the line; a credit given back takes no more.", ['amount' => 'At most '.max(0, $left).'.']);
                }
                $row = $this->create(new InvoiceAdjustment, [
                    'invoice_line_id' => $line->id,
                    'type' => LedgerAdjustmentType::Void,
                    'amount' => $amount,
                    'reason' => $reason,
                    ...$this->keyColumns->columns($by, 'invoice_adjustments', 'made'),
                ]);
                $this->create(new Credit, ['payer_person_id' => $to, 'amount' => $amount, 'currency' => $this->reader->currency(), 'reason' => $reason, 'from_payment_id' => $from instanceof Payment ? $from->id : null, 'from_line_id' => null, 'given_back_of_line_id' => $line->id, 'awaiting_decision' => false, 'brought_by_import' => false]);
                $this->runPaidInFull([$line], [$line->id => $figures->paidInFull], null);

                return $row;
            });
        } catch (PayerNoLongerStands) {
            return StandardRefusals::notFound();
        }
    }

    /**
     * Write an adjustment of a line under the locks of its payers, its amount decided there from the line's
     * figures ({@see adjust()}).
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  InvoiceLine  $line  One of its lines.
     * @param  LedgerAdjustmentType  $type  A void, or an amount waived.
     * @param  \Closure(LineFigures): ?int  $amountOf  How much, given what the line comes to under the locks;
     *                                                 null to write nothing.
     * @param  string  $reason  Why.
     * @param  ActedBy  $madeBy  The admin or the integration key who makes it, or the system.
     * @return InvoiceAdjustment|Refusal|null Null where `amountOf` answered null.
     *
     * @throws \LogicException When an import run calls it, the line is not the invoice's or the amount is
     *                         not above nothing.
     * @throws PaidLineHandlerFailed When the handler of the line it leaves paid in full throws: nothing is written.
     */
    private function adjusting(Invoice $invoice, InvoiceLine $line, LedgerAdjustmentType $type, \Closure $amountOf, string $reason, ActedBy $madeBy): InvoiceAdjustment|Refusal|null
    {
        $this->refuseImport();
        if ($line->invoice_id !== $invoice->id) {
            throw new \LogicException('An adjustment takes an amount above nothing off a line of its own invoice.');
        }
        $payer = Person::query()->whereKey($invoice->payer_person_id)->first();
        if ($payer === null) {
            throw new \LogicException('An invoice\'s payer is always on file.');
        }

        try {
            return $this->connections->connection()->transaction(function () use ($line, $type, $amountOf, $reason, $madeBy, $payer, $invoice): InvoiceAdjustment|Refusal|null {
                // A household's invoice is paid by its present payer, and what a void gives back goes to each
                // who paid it: every one of them is locked, in the order of their keys, so an adjustment and a
                // payment of it never overlap.
                $this->lockPayersOf([$line], [$payer->id]);
                $figures = $this->reader->figures([$line->id])[$line->id];
                $amount = $amountOf($figures);
                if ($amount === null) {
                    return null;
                }
                if ($amount <= 0) {
                    throw new \LogicException('An adjustment takes an amount above nothing off a line of its own invoice.');
                }
                $refusal = $this->adjustmentRefusal($figures, $type, $amount, $invoice->currency);
                if ($refusal !== null) {
                    return $refusal;
                }
                if ($type === LedgerAdjustmentType::Void && $this->underWay->getHeld($line) > 0) {
                    return new Refusal(RefusalCode::RefundUnderWay, 'A refund of this line is on its way at the payment company, so it is not voided now. Void it once the refund is settled.', 'A refund confirmed and not yet settled holds part of the line; a void now could give the same money back twice.');
                }
                $row = $this->create(new InvoiceAdjustment, [
                    'invoice_line_id' => $line->id,
                    'type' => $type,
                    'amount' => $amount,
                    'reason' => $reason,
                    ...$this->keyColumns->columns($madeBy, 'invoice_adjustments', 'made'),
                ]);
                if ($type === LedgerAdjustmentType::Void) {
                    $this->giveBack($payer, $line);
                }
                $this->runPaidInFull([$line], [$line->id => $figures->paidInFull], null);

                return $row;
            });
        } catch (PayerNoLongerStands) {
            return StandardRefusals::notFound();
        }
    }

    /**
     * Void an invoice whole (PAY-5, PAY-40): each of its lines not void yet is voided by
     * what is left of it, a row of its own with the reason, its lines that give back among them, so every
     * line reads void and the invoice void. It is for an invoice that only its own lines and credit have
     * paid, such as a change of plan whose charge failed: what one of its lines gave another is undone with
     * them, so it leaves no debt and nothing given back of them, and what credit paid of a line comes back as
     * credit to the payer whose credit it was, a row that names the line (PAY-32). No handler runs, and
     * nothing a handler did is undone. An invoice void whole already is answered as it stands, and nothing is
     * written.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  string  $reason  Why, kept on each void.
     * @param  ?Person  $madeBy  The admin who voids it; null for the system.
     * @return Invoice|Refusal A refusal with code `paymentUnderWay` where a payment paid any of a line not void
     *                         yet, or an unsettled charge pays one, since what they paid would have to
     *                         come back; or `notFound` for a payer merged into another person while it was on
     *                         its way.
     *
     * @throws \LogicException When an import run calls it, or a line of it that gives back left credit beyond
     *                         what the invoice's other lines took, which no void can take back.
     */
    public function voidWhole(Invoice $invoice, string $reason, ?Person $madeBy = null): Invoice|Refusal
    {
        $this->refuseImport();
        $keys = array_values(array_unique([$invoice->payer_person_id, $invoice->presentPayerKey()]));
        sort($keys);
        $payers = Person::query()->whereIn('id', $keys)->orderBy('id')->get()->all();
        if (count($payers) !== count($keys)) {
            throw new \LogicException('An invoice\'s payer is always on file.');
        }

        // Each payer whose credit paid a line too, whose ledger rows the credit given back writes: credit is
        // spent by the invoice's present payer alone, so one is never added once the locks are taken.
        $creditPayers = array_map(static fn (mixed $key): int => (int) $key, Credit::query()->whereIn('id', PaymentAllocation::query()->whereIn('invoice_line_id', InvoiceLine::query()->where('invoice_id', $invoice->id)->select('id'))->whereNotNull('credit_id')->select('credit_id'))->distinct()->pluck('payer_person_id')->all());

        try {
            return $this->connections->connection()->transaction(function () use ($invoice, $reason, $madeBy, $payers, $creditPayers): Invoice|Refusal {
                // Every ledger lock first, then every row, each in key order, as every other write takes them.
                $this->lockPayersOf([], array_values([...array_map(static fn (Person $payer): int => $payer->id, $payers), ...$creditPayers]));
                $lines = $this->reader->linesOf($invoice);
                $figures = $this->reader->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines));
                $open = array_values(array_filter($lines, static fn (InvoiceLine $line): bool => ! $figures[$line->id]->void));
                if ($open === []) {
                    return $invoice;
                }
                $openKeys = array_map(static fn (InvoiceLine $line): int => $line->id, $open);
                $paidFromOutside = PaymentAllocation::query()->whereIn('invoice_line_id', $openKeys)->whereNotNull('payment_id')->exists();
                if ($paidFromOutside || $this->charges->hasChargeForAny($open)) {
                    return new Refusal(RefusalCode::PaymentUnderWay, 'A payment of this invoice is recorded or on its way, so it is not voided whole.', 'A payment or a charge not yet settled pays a line of it; a void whole gives back only credit spent, so it takes only an invoice its own lines and credit alone have paid.');
                }
                if (Credit::query()->whereIn('from_line_id', array_map(static fn (InvoiceLine $line): int => $line->id, $lines))->exists()) {
                    throw new \LogicException('A line of this invoice that gives back left credit, which a void whole cannot take back.');
                }
                foreach ($open as $line) {
                    $left = abs($figures[$line->id]->total) - $figures[$line->id]->voided;
                    if ($left > 0) {
                        $this->create(new InvoiceAdjustment, [
                            'invoice_line_id' => $line->id,
                            'type' => LedgerAdjustmentType::Void,
                            'amount' => $left,
                            'reason' => $reason,
                            'made_by_person_id' => $madeBy?->id,
                        ]);
                    }
                    $this->creditSpentBack($line);
                }
                $this->log->info('Invoice voided whole', ['invoiceId' => $invoice->public_id, 'lines' => count($open)]);

                return $invoice;
            });
        } catch (PayerNoLongerStands) {
            return StandardRefusals::notFound();
        }
    }

    /**
     * Give a payer credit (PAY-41): an amount in their favor, spent against what they owe. A credit given
     * for a record elsewhere, such as a referral's reward (REF-4), names that record and is given once for
     * it: under the payer's lock the credit that names it is read first and answered, and nothing more is
     * given. It is ordinary credit in every other way.
     *
     * @param  Person  $payer  The payer.
     * @param  Money  $amount  How much, above nothing.
     * @param  string  $reason  Why.
     * @param  ?string  $sourceRecord  The record it is given for, which names it once; null for a credit given by hand, which a repeat gives again.
     * @return Credit|Refusal A refusal with code `currencyRefused` for an amount in another currency, or
     *                        `notFound` for a payer merged into another person.
     *
     * @throws \LogicException When an import run calls it, the amount is not above nothing, the source
     *                         record is blank, or the credit given for it is of another payer or another amount.
     */
    public function giveCredit(Person $payer, Money $amount, string $reason, ?string $sourceRecord = null): Credit|Refusal
    {
        $this->refuseImport();
        if ($amount->amount <= 0) {
            throw new \LogicException('A credit is above nothing.');
        }
        if ($sourceRecord !== null && trim($sourceRecord) === '') {
            throw new \LogicException('A credit names a record only by its id.');
        }
        $refusal = $this->currencyRefusal([$amount]);
        if ($refusal !== null) {
            return $refusal;
        }

        try {
            return $this->connections->connection()->transaction(function () use ($payer, $amount, $reason, $sourceRecord): Credit {
                $this->lock($payer);
                $existing = $sourceRecord === null ? null : $this->existingCredit($payer, $amount, $sourceRecord);
                if ($existing !== null) {
                    return $existing;
                }

                return $this->credit($payer, $amount->amount, $reason, awaitingDecision: false, silent: false, sourceRecord: $sourceRecord);
            });
        } catch (PayerNoLongerStands) {
            return StandardRefusals::notFound();
        }
    }

    /**
     * Void a credit a reimbursement request gave, taking it back whole (PAY-5, PAY-77): a row of its own names the
     * credit, why, and who voided it, and the credit is spent and paid out no more. It is written only while the
     * whole of the credit is left to spend: none of it spent on a line, taken back by a refund, paid out, held by a
     * refund on its way or by a purchase open now ({@see LedgerReader::creditsToSpend()}). It takes the payer's
     * payment-methods lock, then their ledger lock, as a release of credit does, so no charge spends it meanwhile.
     * A credit voided already is answered as it is, and nothing more is written.
     *
     * @param  Credit  $credit  The credit, given for a reimbursement request.
     * @param  string  $reason  Why.
     * @param  ActedBy  $by  The person or the integration key who voids it.
     * @return CreditVoid|Refusal A refusal with code `notEnoughCredit` where any of the credit is spent, paid out or
     *                            held, or `notFound` for a payer merged into another person while it was on its way.
     *
     * @throws \LogicException When an import run calls it, the system voids it, or the credit's payer is not on file.
     */
    public function voidCredit(Credit $credit, string $reason, ActedBy $by): CreditVoid|Refusal
    {
        $this->refuseImport();
        if ($by->isSystem()) {
            throw new \LogicException('A credit is voided by a person or a key, never by the system.');
        }
        $payer = Person::query()->whereKey($credit->payer_person_id)->first();
        if ($payer === null) {
            throw new \LogicException('A credit\'s payer is always on file.');
        }

        try {
            return $this->connections->connection()->transaction(function () use ($credit, $payer, $reason, $by): CreditVoid|Refusal {
                $this->lockToCharge($payer->id);
                $this->lock($payer);
                $voided = CreditVoid::query()->where('credit_id', $credit->id)->first();
                if ($voided instanceof CreditVoid) {
                    return $voided;
                }
                $left = 0;
                foreach ($this->reader->creditsToSpend($payer) as ['credit' => $each, 'left' => $room]) {
                    if ($each->id === $credit->id) {
                        $left = $room;
                    }
                }
                if ($left !== $credit->amount) {
                    return new Refusal(RefusalCode::NotEnoughCredit, 'Some of this credit is spent or paid out already, so it can\'t be taken back.', 'Of the credit, '.$left.' is left to spend of '.$credit->amount.'; a void takes it back only whole.');
                }
                $void = $this->create(new CreditVoid, ['credit_id' => $credit->id, 'reason' => $reason, ...$this->keyColumns->columns($by, 'credit_voids', 'voided')]);
                $this->log->info('A credit was voided and taken back whole', ['creditId' => $credit->public_id, 'creditVoidId' => $void->public_id]);

                return $void;
            });
        } catch (PayerNoLongerStands) {
            return StandardRefusals::notFound();
        }
    }

    /**
     * Spend a payer's credit on what an invoice owes (PAY-32, PAY-41): the oldest credit first, each line in
     * turn, up to a most where one is given. It is the one spender of credit, for dues and for everything
     * bought: what it may spend is what {@see LedgerReader::creditsToSpend()} leaves under the payer's lock,
     * so a credit awaiting a decision and not released, an imported one, and what open purchases hold are
     * left unspent, but the hold of the purchase being placed, which this spends. A line it pays in full runs
     * its handler; where one throws, that credit is left unspent, the fault is logged, and no further credit
     * is spent.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  ?int  $most  The most to spend, in minor units; null for as much as the invoice owes.
     * @param  ?int  $forPurchaseKey  The row key of the purchase being placed, whose own hold this spends;
     *                                null for none.
     * @param  ?list<int>  $onlyLineKeys  The row keys of the invoice's lines it pays, in the invoice's order, as
     *                                    a charge of some of its lines spends it first; null for every line
     *                                    that charges something.
     * @return int|Refusal How much was spent, in minor units; a refusal with code `inChargeElsewhere` for an
     *                     invoice an import brought that its source still bills
     *                     ({@see LedgerReader::billedAtSource()}), or `notFound` for a payer merged into
     *                     another person while it was on its way.
     *
     * @throws \LogicException When an import run calls it, the most is below nothing, or the invoice's payer
     *                         is not on file.
     */
    public function spendCredit(Invoice $invoice, ?int $most = null, ?int $forPurchaseKey = null, ?array $onlyLineKeys = null): int|Refusal
    {
        $this->refuseImport();
        if ($most !== null && $most < 0) {
            throw new \LogicException('The most credit to spend is not below nothing.');
        }
        $payer = Person::query()->whereKey($invoice->presentPayerKey())->first();
        if ($payer === null) {
            throw new \LogicException('An invoice\'s payer is always on file.');
        }

        try {
            return $this->connections->connection()->transaction(function () use ($invoice, $payer, $most, $forPurchaseKey, $onlyLineKeys): int|Refusal {
                $this->lock($payer);
                if ($this->reader->billedAtSource($invoice)) {
                    return self::billedAtSourceRefusal();
                }
                $lines = $this->charging($invoice);
                if ($onlyLineKeys !== null) {
                    $lines = array_values(array_filter($lines, static fn (InvoiceLine $line): bool => in_array($line->id, $onlyLineKeys, true)));
                }
                $spent = 0;
                foreach ($this->reader->creditsToSpend($payer, exceptPurchaseKey: $forPurchaseKey) as ['credit' => $credit, 'left' => $left]) {
                    $room = $most === null ? $left : min($left, $most - $spent);
                    if ($room <= 0) {
                        break;
                    }
                    try {
                        $spent += $this->connections->connection()->transaction(function () use ($lines, $room, $credit): int {
                            $before = $this->paidInFullOf($lines);
                            $paid = $this->allocate($lines, $room, ['credit_id' => $credit->id]);
                            $this->runPaidInFull($lines, $before, null);

                            return $paid;
                        });
                    } catch (PaidLineHandlerFailed $failed) {
                        $this->log->error('A handler of a line paid in full threw; the credit is left unspent', ['payerPersonId' => $payer->public_id, 'invoiceId' => $invoice->public_id, 'failure' => $failed->getMessage()]);

                        break;
                    }
                }
                if ($spent > 0) {
                    $this->log->info('Credit spent on an invoice', ['payerPersonId' => $payer->public_id, 'invoiceId' => $invoice->public_id, 'spent' => $spent]);
                }

                return $spent;
            });
        } catch (PayerNoLongerStands) {
            return StandardRefusals::notFound();
        }
    }

    /**
     * Push the receipt of an invoice its payer's credit paid in full with no payment, inside the transaction
     * that spent it (PAY-32): the same receipt a payment sends, saying it was paid with their credit, sent
     * once it commits and only where the invoice still stands so ({@see LedgerNotices::PAID_WITH_CREDIT}).
     *
     * @param  Invoice  $invoice  The invoice.
     */
    public function tellPaidWithCredit(Invoice $invoice): void
    {
        $this->jobs->dispatch(new SendLedgerNotice(LedgerNotices::PAID_WITH_CREDIT, $invoice->public_id));
    }

    /**
     * What of a payer's credit would come off a charge, read under the payer's lock, which it takes for the
     * caller's transaction after the payer's payment-methods lock ({@see lockToCharge()}), so a caller takes
     * it before any ledger lock or row of its own (PAY-32): the least of what they may spend now ({@see LedgerReader::creditApplied()})
     * and the charge. A call that holds the amount its caller was shown to what it charges asks it, so the
     * amount shown, the credit then spent on the invoice it raises ({@see spendCredit()}) and what the method
     * is charged are worked out once, under the locks the charge takes, and no other write of the payer's
     * credit comes between.
     *
     * @param  Person  $payer  The payer.
     * @param  int  $charge  What would be charged before credit, in minor units.
     * @return int|Refusal In minor units; a refusal with code `notFound` for a payer merged into another person.
     *
     * @throws \LogicException Outside a transaction.
     */
    public function creditToApply(Person $payer, int $charge): int|Refusal
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('The credit a charge takes is read inside the transaction that charges it.');
        }
        if ($charge <= 0) {
            return 0;
        }
        // The payer's payment-methods lock before their ledger lock, the one order (see the class's comment),
        // since what is left is charged under it.
        $this->lockToCharge($payer->id);
        try {
            $this->lock($payer);
        } catch (PayerNoLongerStands) {
            return StandardRefusals::notFound();
        }

        return $this->reader->creditApplied($payer, $charge);
    }

    /**
     * Order a payer's credit paid out to them outside the system (PAY-41). Nothing is written to the
     * ledger: the credit is spent when the payout is confirmed.
     *
     * @param  Person  $payer  Whose credit.
     * @param  Money  $amount  How much, above nothing.
     * @param  LedgerExternalMethod  $method  How it is paid.
     * @param  ?string  $note  A note.
     * @param  ActedBy  $orderedBy  The admin or the integration key who orders it.
     * @return CreditPayoutOrder|Refusal A refusal with code `notEnoughCredit` for more than the payer has
     *                                   in credit, `currencyRefused` for another currency, or `notFound` for
     *                                   a payer merged into another person while it was on its way.
     *
     * @throws \LogicException When an import run calls it, or the amount is not above nothing.
     */
    public function orderPayout(Person $payer, Money $amount, LedgerExternalMethod $method, ?string $note, ActedBy $orderedBy): CreditPayoutOrder|Refusal
    {
        $this->refuseImport();
        if ($amount->amount <= 0) {
            throw new \LogicException('A payout is above nothing.');
        }
        $refusal = $this->currencyRefusal([$amount]);
        if ($refusal !== null) {
            return $refusal;
        }

        try {
            return $this->connections->connection()->transaction(function () use ($payer, $amount, $method, $note, $orderedBy): CreditPayoutOrder|Refusal {
                $this->lock($payer);
                $refusal = $this->creditRefusal($payer, $amount);
                if ($refusal !== null) {
                    return $refusal;
                }

                return $this->create(new CreditPayoutOrder, ['payer_person_id' => $payer->id, 'amount' => $amount->amount, 'currency' => $amount->currency, 'method' => $method, 'note' => $note, ...$this->keyColumns->columns($orderedBy, 'credit_payout_orders', 'ordered')]);
            });
        } catch (PayerNoLongerStands) {
            return StandardRefusals::notFound();
        }
    }

    /**
     * Confirm that a payout of credit was made (PAY-41, SEC-59): it spends the payer's credit by the
     * order's amount. An order confirmed before is answered with its confirmation, and spends nothing
     * again. An order older than the days the setting {@see LedgerSettings::PAYOUT_ORDER_DAYS} gives has
     * lapsed and is never confirmed: its age is worked out from when it was ordered, and nothing is stored.
     *
     * @param  CreditPayoutOrder  $order  The order.
     * @param  ActedBy  $confirmedBy  The admin or the integration key who confirms it.
     * @return CreditPayout|Refusal A refusal with code `payoutOrderLapsed` for an order that has lapsed,
     *                              `notEnoughCredit` where the payer has less than the order's amount in
     *                              credit, or `notFound` for a payer merged into another person while it
     *                              was on its way.
     *
     * @throws \LogicException When an import run calls it, or the order's payer is not on file.
     */
    public function confirmPayout(CreditPayoutOrder $order, ActedBy $confirmedBy): CreditPayout|Refusal
    {
        $this->refuseImport();
        $payer = Person::query()->whereKey($order->payer_person_id)->first();
        if ($payer === null) {
            throw new \LogicException('A payout order\'s payer is always on file.');
        }

        try {
            return $this->connections->connection()->transaction(function () use ($order, $confirmedBy, $payer): CreditPayout|Refusal {
                $this->lock($payer);
                $existing = $this->reader->payoutOf($order);
                if ($existing !== null) {
                    return $existing;
                }
                if ($this->payoutOrderHasLapsed($order)) {
                    $days = $this->settings->integer(LedgerSettings::PAYOUT_ORDER_DAYS);

                    return new Refusal(RefusalCode::PayoutOrderLapsed, "That payout was ordered more than {$days} days ago and can no longer be confirmed. Order it again.", "An order to pay credit out can be confirmed for {$days} days after it is ordered.");
                }
                $refusal = $this->creditRefusal($payer, new Money($order->amount, $order->currency));
                if ($refusal !== null) {
                    return $refusal;
                }

                return $this->create(new CreditPayout, ['credit_payout_order_id' => $order->id, ...$this->keyColumns->columns($confirmedBy, 'credit_payouts', 'confirmed')]);
            });
        } catch (PayerNoLongerStands) {
            return StandardRefusals::notFound();
        }
    }

    /**
     * Whether an order to pay credit out has lapsed (PAY-41), the one decider of it, which the confirming
     * write and every read of where an order stands ask: it is older than the days the setting
     * {@see LedgerSettings::PAYOUT_ORDER_DAYS} gives, to the second, so an order exactly that old has not.
     * Its age is worked out from when it was ordered and the time now, by the setting as it stands, and
     * nothing is stored. Whether it was confirmed is not asked here.
     *
     * @param  CreditPayoutOrder  $order  The order.
     */
    public function payoutOrderHasLapsed(CreditPayoutOrder $order): bool
    {
        $days = $this->settings->integer(LedgerSettings::PAYOUT_ORDER_DAYS);

        return $order->created_at->getTimestamp() < $this->clock->now()->modify("-{$days} days")->getTimestamp();
    }

    /**
     * Write an invoice an import brings (MIG-2, MIG-22, MIG-23): as {@see raise()} writes one, marked as the
     * import's, dated the moment the source raised it, announcing nothing, running no handler and sending
     * nothing. Brought again with the same origin key, it is answered as it is and nothing is written.
     *
     * @param  NewInvoice  $invoice  The invoice, with the import's own reference as its origin key and,
     *                               where the source gives one, the moment it was raised there.
     * @return Invoice|Refusal A refusal with code `currencyRefused` for a line in another currency, or
     *                         `notFound` for a payer merged into another person.
     *
     * @throws \LogicException When anyone but an import run calls it, the invoice has no origin key, or the
     *                         origin key names another payer's invoice.
     */
    public function bringInvoice(NewInvoice $invoice): Invoice|Refusal
    {
        $this->requireImport();
        if ($invoice->originKey === null) {
            throw new \LogicException('An invoice an import brings carries the import\'s own reference as its origin key, so a second run brings it once.');
        }

        return $this->raising($invoice, true);
    }

    /**
     * Write a payment an import brings (MIG-2, MIG-22, MIG-23): as {@see recordPayment()} writes one,
     * marked as the import's, announcing nothing, running no handler and sending nothing. It pays only
     * lines of invoices an import brought, so no line raised here is paid in full without its handler.
     *
     * @param  NewPayment  $payment  The payment, with the import's own reference.
     * @return Payment|Refusal A refusal with code `currencyRefused` for an amount in another currency, or
     *                         `notFound` for a payer merged into another person.
     *
     * @throws \LogicException When anyone but an import run calls it, or a line is of an invoice raised here.
     */
    public function bringPayment(NewPayment $payment): Payment|Refusal
    {
        $this->requireImport();

        return $this->paying($payment, true);
    }

    /**
     * Void what is still owed of an invoice an import brought, for the import alone, where the source voided
     * or deleted it after it was brought (MIG-3, P7): each line not void that owes something is voided by
     * what it owes, a row of its own with the reason, by the system; a line paid in full stays paid, since
     * the money was received and the payment's fate is its own record's. No handler runs and nothing is
     * announced or given back. Written under the lock of every payer of its lines. An invoice of which no
     * line owes anything is answered as it stands, and nothing is written.
     *
     * @param  Invoice  $invoice  The invoice, brought by an import.
     * @param  string  $reason  Why, kept on each void.
     * @return Invoice|Refusal A refusal with code `paymentUnderWay` where a payment taken here, not one an
     *                         import brought, paid any of a line of it, or `notFound` for a payer merged into
     *                         another person while it was on its way.
     *
     * @throws \LogicException When anyone but an import run calls it, the invoice is not one an import
     *                         brought, or its payer is not on file.
     */
    public function voidBroughtInvoice(Invoice $invoice, string $reason): Invoice|Refusal
    {
        $this->requireImport();
        if (! $invoice->brought_by_import) {
            throw new \LogicException('The import voids only an invoice it brought.');
        }
        $payer = Person::query()->whereKey($invoice->payer_person_id)->first();
        if ($payer === null) {
            throw new \LogicException('An invoice\'s payer is always on file.');
        }

        try {
            return $this->connections->connection()->transaction(function () use ($invoice, $reason, $payer): Invoice|Refusal {
                $lines = $this->reader->linesOf($invoice);
                $this->lockPayersOf($lines, [$payer->id]);
                $keys = array_map(static fn (InvoiceLine $line): int => $line->id, $lines);
                $paidHere = PaymentAllocation::query()->whereIn('invoice_line_id', $keys)
                    ->whereIn('payment_id', Payment::query()->select('id')->where('brought_by_import', false))->exists();
                if ($paidHere) {
                    return new Refusal(RefusalCode::PaymentUnderWay, 'A payment taken here paid part of this invoice, so it is not voided as the source voided it.', 'A payment not brought by an import pays a line of the invoice; the import voids only what the source alone was paid.');
                }
                $figures = $this->reader->figures($keys);
                $voided = 0;
                foreach ($lines as $line) {
                    $owed = $figures[$line->id]->void ? 0 : $figures[$line->id]->owed();
                    if ($owed <= 0) {
                        continue;
                    }
                    $this->create(new InvoiceAdjustment, [
                        'invoice_line_id' => $line->id,
                        'type' => LedgerAdjustmentType::Void,
                        'amount' => $owed,
                        'reason' => $reason,
                        'made_by_person_id' => null,
                    ]);
                    $voided++;
                }
                if ($voided > 0) {
                    $this->log->info('An invoice an import brought was voided as its source voided it', ['invoiceId' => $invoice->public_id, 'lines' => $voided]);
                }

                return $invoice;
            });
        } catch (PayerNoLongerStands) {
            return StandardRefusals::notFound();
        }
    }

    /**
     * Void a payment an import brought, for the import alone, where the source deleted it after it was
     * brought (PAY-5, MIG-3, P7): a row of its own names the payment and why, by the system, after which the
     * payment pays nothing, each line it paid reads owed again by what it paid, and the credit it left reads
     * void with it ({@see LedgerReader}). Every row stays. No handler runs and nothing is announced. Written
     * under the payer's ledger lock; a payment voided already is answered with its void, and nothing more is
     * written.
     *
     * @param  Payment  $payment  The payment, brought by an import.
     * @param  string  $reason  Why.
     * @return PaymentVoid|Refusal A refusal with code `notFound` for a payer merged into another person while
     *                             it was on its way.
     *
     * @throws \LogicException When anyone but an import run calls it, the payment is not one an import
     *                         brought, or its payer is not on file.
     */
    public function voidBroughtPayment(Payment $payment, string $reason): PaymentVoid|Refusal
    {
        $this->requireImport();
        if (! $payment->brought_by_import) {
            throw new \LogicException('The import voids only a payment it brought.');
        }
        $payer = Person::query()->whereKey($payment->payer_person_id)->first();
        if ($payer === null) {
            throw new \LogicException('A payment\'s payer is always on file.');
        }

        try {
            return $this->connections->connection()->transaction(function () use ($payment, $payer, $reason): PaymentVoid {
                $this->lock($payer);
                $voided = PaymentVoid::query()->where('payment_id', $payment->id)->first();
                if ($voided instanceof PaymentVoid) {
                    return $voided;
                }
                $void = $this->create(new PaymentVoid, ['payment_id' => $payment->id, 'reason' => $reason, 'voided_by_person_id' => null, 'voided_by_integration_key_id' => null]);
                $this->log->info('A payment an import brought was voided as its source deleted it', ['paymentId' => $payment->public_id, 'paymentVoidId' => $void->public_id]);

                return $void;
            });
        } catch (PayerNoLongerStands) {
            return StandardRefusals::notFound();
        }
    }

    /**
     * Raise an invoice, quietly for an import. Where a handler throws, the invoice is raised again with its
     * lines that give back kept whole as credit, spent on nothing. A line that gives back part of a line
     * already charged is held to what that line still stands at ({@see givingBackRefusal()}), under the lock
     * of every payer of that line, taken with the invoice's payer's in the order of their keys.
     *
     * @param  NewInvoice  $invoice  The invoice.
     * @param  bool  $silent  Whether it is the import's.
     * @return Invoice|Refusal A refusal with code `currencyRefused`, `notFound`, `refundUnderWay` or
     *                         `refundTooLarge`, as {@see raise()} answers them.
     *
     * @throws \LogicException When the origin key names another payer's invoice, or a line names a line to
     *                         give back part of that is not on file.
     * @throws PaidLineHandlerFailed When the handler of a line priced at nothing throws.
     */
    private function raising(NewInvoice $invoice, bool $silent): Invoice|Refusal
    {
        $refusal = $this->currencyRefusal(array_map(static fn (PricedLine $line): Money => $line->item->amount, $invoice->lines));
        if ($refusal !== null) {
            return $refusal;
        }

        $givenBack = $this->linesGivenBack($invoice);

        try {
            return $this->connections->connection()->transaction(function () use ($invoice, $silent, $givenBack): Invoice|Refusal {
                if ($invoice->chargeOrdered) {
                    // Its charge is ordered in this transaction: that lock comes first in the one order.
                    $this->lockToCharge($invoice->payer->id);
                }
                $this->lockPayersOf(array_values(array_map(static fn (array $named): InvoiceLine => $named['line'], $givenBack)), [$invoice->payer->id]);
                if ($invoice->originKey !== null) {
                    $existing = Invoice::query()->where('origin_key', $invoice->originKey)->first();
                    if ($existing !== null) {
                        if ($existing->payer_person_id !== $invoice->payer->id) {
                            throw new \LogicException('An origin key names one invoice of one payer.');
                        }

                        return $existing;
                    }
                }
                $refusal = $this->givingBackRefusal($givenBack, $invoice->payer);
                if ($refusal !== null) {
                    return $refusal;
                }
                try {
                    return $this->connections->connection()->transaction(fn (): Invoice => $this->invoiceRows($invoice, $silent, true));
                } catch (PaidLineHandlerFailed $failed) {
                    $givesBack = array_filter($invoice->lines, static fn (PricedLine $line): bool => $line->total()->amount < 0);
                    if ($givesBack === []) {
                        throw $failed;
                    }
                    $this->log->error('A handler of a line paid in full threw; the invoice\'s lines that give back are kept as credit', ['payerPersonId' => $invoice->payer->public_id, 'failure' => $failed->getMessage()]);

                    return $this->connections->connection()->transaction(fn (): Invoice => $this->invoiceRows($invoice, $silent, false));
                }
            });
        } catch (PayerNoLongerStands) {
            return StandardRefusals::notFound();
        }
    }

    /**
     * The lines already charged that an invoice's lines give back part of, by row key, each with what the
     * invoice's lines give back of it in all, tax included.
     *
     * @param  NewInvoice  $invoice  The invoice.
     * @return array<int, array{line: InvoiceLine, amount: Money}>
     *
     * @throws \LogicException When a line names a line that is not on file.
     */
    private function linesGivenBack(NewInvoice $invoice): array
    {
        $given = [];
        foreach ($invoice->lines as $priced) {
            if ($priced->item->givesBackLineId === null) {
                continue;
            }
            $line = InvoiceLine::query()->where('public_id', $priced->item->givesBackLineId)->first();
            if ($line === null) {
                throw new \LogicException('A line that gives back part of a charge names a line on file.');
            }
            $back = $priced->total()->negated();
            $given[$line->id] = ['line' => $line, 'amount' => isset($given[$line->id]) ? $given[$line->id]['amount']->plus($back) : $back];
        }

        return $given;
    }

    /**
     * The refusal of lines that give back more of a line already charged than it still stands at, or that
     * give back part of one while a refund of it is on its way, which might give the same money back twice
     * (PAY-16); null where each line can take what is given back of it. Read under the lock of every
     * payer of those lines.
     *
     * @param  array<int, array{line: InvoiceLine, amount: Money}>  $givenBack  Each line with what is given back of it.
     * @param  Person  $payer  The invoice's payer.
     */
    private function givingBackRefusal(array $givenBack, Person $payer): ?Refusal
    {
        if ($givenBack === []) {
            return null;
        }
        $figures = $this->reader->figures(array_keys($givenBack));
        foreach ($givenBack as $key => ['line' => $line, 'amount' => $amount]) {
            if ($this->underWay->getHeld($line) > 0) {
                return new Refusal(RefusalCode::RefundUnderWay, 'A refund of the line this gives back part of is on its way at the payment company, so it is not raised now. Try again once the refund is settled.', 'A refund confirmed and not yet settled holds part of the line; giving back part of it now could give the same money back twice.');
            }
            $standing = max(0, $figures[$key]->standing());
            if ($amount->amount > $standing) {
                $this->log->warning('A line that gives back part of a charge was refused for more than the charge still stands at', ['payerPersonId' => $payer->public_id, 'lineId' => $line->public_id, 'givenBack' => $amount->amount, 'standing' => $standing]);

                return new Refusal(RefusalCode::RefundTooLarge, 'That gives back more than is left of the line it gives back part of.', "The line {$line->public_id} still stands at {$standing}.");
            }
        }

        return null;
    }

    /**
     * Write an invoice's rows, the invoice with the legal name its payer has at this moment, which it keeps
     * (MEM-13), spend its lines that give back on its other lines where asked, keep the
     * rest of them as credit, and, unless it is the import's, run the handler of each line it pays in full and
     * push the job that tells the payer of an invoice still owing whose charge is not ordered with it.
     *
     * @param  NewInvoice  $invoice  The invoice.
     * @param  bool  $silent  Whether it is the import's.
     * @param  bool  $spend  Whether its lines that give back are spent on its other lines.
     *
     * @throws PaidLineHandlerFailed When a handler throws.
     */
    private function invoiceRows(NewInvoice $invoice, bool $silent, bool $spend): Invoice
    {
        $row = $this->create(new Invoice, [
            'payer_person_id' => $invoice->payer->id,
            ...$this->legalNames->toWrite($invoice->payer->id),
            'type' => $invoice->type,
            'origin_key' => $invoice->originKey,
            'reason' => $invoice->reason,
            'currency' => $this->reader->currency(),
            'raised_at' => $invoice->raisedAt ?? $this->clock->now(),
            'due_on' => $invoice->dueOn,
            ...$this->keyColumns->columns($invoice->raiser(), 'invoices', 'raised'),
            'brought_by_import' => $silent,
        ]);
        $lines = [];
        foreach ($invoice->lines as $position => $priced) {
            $line = $this->create(new InvoiceLine, [
                'invoice_id' => $row->id,
                'position' => $position,
                'type' => $priced->item->type,
                'for_record' => $priced->item->forId,
                'words' => $priced->item->words,
                'amount' => $priced->beforeTax()->amount,
                'term_starts_on' => $priced->item->term?->startsOn,
                'term_ends_on' => $priced->item->term?->endsOn,
                'tax_class_key' => $priced->taxClassKey,
                'gives_back_of_line_id' => $priced->item->givesBackLineId === null ? null : (int) InvoiceLine::query()->where('public_id', $priced->item->givesBackLineId)->value('id'),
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
        foreach ($lines as [$line, $total]) {
            if ($total >= 0) {
                continue;
            }
            $spent = $spend ? $this->allocate($charges, -$total, ['from_line_id' => $line->id]) : 0;
            if (-$total > $spent) {
                $this->create(new Credit, ['payer_person_id' => $invoice->payer->id, 'amount' => -$total - $spent, 'currency' => $row->currency, 'reason' => $line->words, 'from_payment_id' => null, 'from_line_id' => $line->id, 'given_back_of_line_id' => null, 'awaiting_decision' => false, 'brought_by_import' => $silent]);
            }
        }
        if (! $silent) {
            $this->runPaidInFull(array_values(array_map(static fn (array $pair): InvoiceLine => $pair[0], array_filter($lines, static fn (array $pair): bool => $pair[1] >= 0))), [], null);
            if (! $invoice->chargeOrdered && $this->reader->view($row)->owed() > 0) {
                $this->jobs->dispatch(new SendLedgerNotice(LedgerNotices::INVOICE_RAISED, $row->public_id));
            }
        }

        return $row;
    }

    /**
     * Record a payment, quietly for an import, falling back to {@see awaitingDecision()} where a handler
     * throws, or throwing on where the payment asks it.
     *
     * @param  NewPayment  $payment  The payment.
     * @param  bool  $silent  Whether it is the import's.
     *
     * @throws \LogicException When a line is not one the payment may pay.
     * @throws PaidLineHandlerFailed When a handler throws and the payment asks it thrown on: nothing is written.
     */
    private function paying(NewPayment $payment, bool $silent): Payment|Refusal
    {
        $refusal = $this->currencyRefusal([$payment->amount]);
        if ($refusal !== null) {
            return $refusal;
        }

        try {
            return $this->connections->connection()->transaction(function () use ($payment, $silent): Payment {
                $this->takeLedgerLock($payment->payer->id);
                $this->standing($payment->payer->id, true);
                $existing = $this->existingPayment($payment);
                if ($existing !== null) {
                    return $existing;
                }
                $this->checkLines($payment, $silent);
                try {
                    return $this->connections->connection()->transaction(fn (): Payment => $this->pay($payment, $silent));
                } catch (PaidLineHandlerFailed $failed) {
                    if ($payment->handlerFaultThrows) {
                        // The caller rolls its whole transaction back and tries again (PAY-24).
                        throw $failed;
                    }
                    $this->log->error('A handler of a paid line threw; the payment is kept as credit awaiting a decision', ['payerPersonId' => $payment->payer->public_id, 'reference' => $payment->reference, 'failure' => $failed->getMessage()]);

                    return $this->awaitingDecision($payment, "{$failed->invoiceLine->words} could not be completed.", $payment->restAwaitsDecision);
                }
            });
        } catch (PayerNoLongerStands) {
            return StandardRefusals::notFound();
        }
    }

    /**
     * Write a payment, what it pays and what is left of it, run the handlers of the lines it paid in full, and
     * announce and tell of it unless it is the import's. A payment whose rest awaits a decision keeps the rest
     * as a credit awaiting one, sends no receipt where it paid nothing of any line, and pushes the job of
     * `payment.unapplied` where it left any.
     *
     * @param  NewPayment  $payment  The payment.
     * @param  bool  $silent  Whether it is the import's.
     *
     * @throws PaidLineHandlerFailed When a handler throws.
     */
    private function pay(NewPayment $payment, bool $silent): Payment
    {
        $row = $this->paymentRow($payment, $silent);
        $before = $this->paidInFullOf($payment->lines);
        $short = $payment->restAwaitsDecision ? $this->shortOf($payment) : null;
        $paid = $this->allocate($payment->lines, $payment->amount->amount, ['payment_id' => $row->id], $payment->upTo);
        $rest = $payment->amount->minus(new Money($paid, $payment->amount->currency))->amount;
        if ($rest > 0) {
            $reason = match (true) {
                ! $payment->restAwaitsDecision => 'Paid beyond what was owed.',
                $short !== null => "{$short->words} was already paid or is no longer owed.",
                default => self::BEYOND_PARTS_REASON,
            };
            if ($payment->restAwaitsDecision && $short === null) {
                $this->log->error('A charge paid more than the parts of its lines; the rest awaits a decision', ['payerPersonId' => $payment->payer->public_id, 'reference' => $payment->reference, 'rest' => $rest]);
            }
            $this->create(new Credit, ['payer_person_id' => $payment->payer->id, 'amount' => $rest, 'currency' => $payment->amount->currency, 'reason' => $reason, 'from_payment_id' => $row->id, 'from_line_id' => null, 'given_back_of_line_id' => null, 'awaiting_decision' => $payment->restAwaitsDecision, 'brought_by_import' => $silent]);
        }
        if (! $silent) {
            $this->runPaidInFull($payment->lines, $before, $row);
            $this->told($row, $payment->receipt && ! ($payment->restAwaitsDecision && $paid === 0));
            if ($payment->restAwaitsDecision && $rest > 0) {
                $this->jobs->dispatch(new SendLedgerNotice(LedgerNotices::PAYMENT_UNAPPLIED, $row->public_id));
            }
        }

        return $row;
    }

    /**
     * The first of a payment's lines that owes less than its part of the payment, so takes less than it;
     * null where each owes its part, or more.
     *
     * @param  NewPayment  $payment  The payment, its parts given as the most it pays of each line.
     */
    private function shortOf(NewPayment $payment): ?InvoiceLine
    {
        $figures = $this->reader->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $payment->lines));
        foreach ($payment->lines as $line) {
            $part = $payment->upTo[$line->id] ?? null;
            $owed = isset($figures[$line->id]) ? $figures[$line->id]->owed() : 0;
            if ($part !== null && $owed < $part) {
                return $line;
            }
        }

        return null;
    }

    /**
     * Write a payment that pays nothing, and a credit of its whole amount awaiting a decision, with the
     * reason its payer is told. Where the payer is told of it by `payment.unapplied`, no receipt is sent,
     * since nothing was applied.
     *
     * @param  NewPayment  $payment  The payment.
     * @param  string  $reason  The credit's reason: the sentence its payer is told of why nothing was given.
     * @param  bool  $unapplied  Whether the payer is told of it by `payment.unapplied`.
     */
    private function awaitingDecision(NewPayment $payment, string $reason, bool $unapplied): Payment
    {
        $row = $this->paymentRow($payment, false);
        $this->create(new Credit, ['payer_person_id' => $payment->payer->id, 'amount' => $payment->amount->amount, 'currency' => $payment->amount->currency, 'reason' => $reason, 'from_payment_id' => $row->id, 'from_line_id' => null, 'given_back_of_line_id' => null, 'awaiting_decision' => true, 'brought_by_import' => false]);
        $this->told($row, $payment->receipt && ! $unapplied);
        if ($unapplied) {
            $this->jobs->dispatch(new SendLedgerNotice(LedgerNotices::PAYMENT_UNAPPLIED, $row->public_id));
        }

        return $row;
    }

    /**
     * Write a credit to a payer that came from no payment and no line.
     *
     * @param  Person  $payer  The payer.
     * @param  int  $amount  How much, in minor units of the organization's currency, above nothing.
     * @param  string  $reason  Why.
     * @param  bool  $awaitingDecision  Whether it waits for the treasurer's decision.
     * @param  bool  $silent  Whether it is the import's.
     * @param  ?string  $sourceRecord  The record it is given for; null for none.
     */
    private function credit(Person $payer, int $amount, string $reason, bool $awaitingDecision, bool $silent, ?string $sourceRecord): Credit
    {
        return $this->create(new Credit, ['payer_person_id' => $payer->id, 'amount' => $amount, 'currency' => $this->reader->currency(), 'reason' => $reason, 'from_payment_id' => null, 'from_line_id' => null, 'given_back_of_line_id' => null, 'awaiting_decision' => $awaitingDecision, 'brought_by_import' => $silent, 'source_record' => $sourceRecord]);
    }

    /**
     * The credit given before for a record; null for none. Read under the payer's lock.
     *
     * @param  Person  $payer  The payer it is given to now.
     * @param  Money  $amount  The amount it is given now.
     * @param  string  $sourceRecord  The record.
     *
     * @throws \LogicException When the record names a credit of another payer or another amount.
     */
    private function existingCredit(Person $payer, Money $amount, string $sourceRecord): ?Credit
    {
        $existing = Credit::query()->where('source_record', $sourceRecord)->first();
        if ($existing !== null && ($existing->payer_person_id !== $payer->id || $existing->amount !== $amount->amount)) {
            throw new \LogicException('A credit\'s source record names one credit, of one payer and one amount.');
        }

        return $existing;
    }

    /**
     * The payment's row, with the legal name its payer has at this moment, which it keeps (MEM-13).
     *
     * @param  NewPayment  $payment  The payment.
     * @param  bool  $silent  Whether it is the import's.
     */
    private function paymentRow(NewPayment $payment, bool $silent): Payment
    {
        return $this->create(new Payment, [
            'payer_person_id' => $payment->payer->id,
            ...$this->legalNames->toWrite($payment->payer->id),
            'method' => $payment->method,
            'plugin' => $payment->pluginId,
            'reference' => $payment->reference,
            'amount' => $payment->amount->amount,
            'currency' => $payment->amount->currency,
            'received_on' => $payment->receivedOn,
            'note' => $payment->note,
            ...$this->keyColumns->columns($payment->recorder(), 'payments', 'recorded'),
            'brought_by_import' => $silent,
        ]);
    }

    /**
     * Announce a payment and, where its payer is sent a receipt, push the job that tells them. A payment
     * that paid donation lines in full and nothing else, with nothing left as credit, sends no receipt of
     * its own: the donation's receipt is its one message ({@see InvoiceLineType::Donation}).
     *
     * @param  Payment  $payment  The payment.
     * @param  bool  $receipt  Whether its payer is sent the receipt.
     */
    private function told(Payment $payment, bool $receipt): void
    {
        $payer = Person::query()->whereKey($payment->payer_person_id)->first();
        $this->hooks->announce(HookName::PaymentSucceeded, ['paymentId' => $payment->public_id, 'personId' => $payer?->public_id]);
        if ($receipt && ! $this->paidDonationsAlone($payment)) {
            $this->jobs->dispatch(new SendLedgerNotice(LedgerNotices::PAYMENT_RECEIVED, $payment->public_id));
        }
    }

    /**
     * Whether the donation's own receipt is the payment's one message: every line it paid is a donation's,
     * it paid at least one, each is paid in full now (the donation's receipt goes only for a line paid in
     * full), and none of the payment was left as credit, which its own receipt tells of.
     *
     * @param  Payment  $payment  The payment.
     */
    private function paidDonationsAlone(Payment $payment): bool
    {
        $allocations = $this->connections->connection()->table('payment_allocations')->join('invoice_lines', 'invoice_lines.id', '=', 'payment_allocations.invoice_line_id')
            ->where('payment_allocations.payment_id', $payment->id)->orderBy('payment_allocations.id')
            ->get(['payment_allocations.invoice_line_id', 'payment_allocations.amount', 'invoice_lines.type']);
        if ($allocations->isEmpty()) {
            return false;
        }
        $lineKeys = [];
        $allocated = 0;
        foreach ($allocations as $allocation) {
            if ($allocation->type !== InvoiceLineType::Donation->value) {
                return false;
            }
            $lineKeys[] = (int) $allocation->invoice_line_id;
            $allocated += (int) $allocation->amount;
        }
        if ($allocated !== $payment->amount) {
            return false;
        }
        foreach ($this->reader->figures(array_values(array_unique($lineKeys))) as $figures) {
            if ($figures->owed() !== 0) {
                return false;
            }
        }

        return true;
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
     * Check that each of a payment's lines is one the payment may pay: a line that charges something, of
     * one of the payer's invoices, and, for the import's payment, of an invoice an import brought. An
     * invoice is the payer's when it was raised for them or they pay it now, as a household's present
     * payer does (MEM-2), or where the payment is of a charge of theirs ordered for the line, whose lines
     * were checked when it was ordered: a charge of a former payer sent before the household's payer
     * changed is still recorded, however many times it changed since (MEM-2).
     *
     * @param  NewPayment  $payment  The payment.
     * @param  bool  $silent  Whether it is the import's.
     *
     * @throws \LogicException When a line is not one it may pay.
     */
    private function checkLines(NewPayment $payment, bool $silent): void
    {
        $invoices = [];
        foreach ($payment->lines as $line) {
            $invoice = $invoices[$line->invoice_id] ?? Invoice::query()->whereKey($line->invoice_id)->first();
            if ($invoice === null || $line->amount <= 0
                || ! (in_array($payment->payer->id, [$invoice->payer_person_id, $invoice->presentPayerKey()], true) || $this->charges->isOrderedFor($payment->reference, $payment->payer->id, $line))) {
                throw new \LogicException('A payment pays only lines of its payer\'s invoices that charge something.');
            }
            if ($silent && ! $invoice->brought_by_import) {
                throw new \LogicException('The import\'s payment pays only lines of invoices an import brought: a line raised here is paid in full with its handler.');
            }
            $invoices[$invoice->id] = $invoice;
        }
    }

    /**
     * The lines of an invoice that charge something, in their order: those a payment or credit pays.
     *
     * @param  Invoice  $invoice  The invoice.
     * @return list<InvoiceLine>
     */
    private function charging(Invoice $invoice): array
    {
        return array_values(array_filter($this->reader->linesOf($invoice), static fn (InvoiceLine $line): bool => $line->amount > 0));
    }

    /**
     * Pay lines in turn from one source, up to what each owes and the most it may pay of each, each line
     * once.
     *
     * @param  list<InvoiceLine>  $lines  The lines, in order.
     * @param  int  $amount  What the source has to pay, in minor units.
     * @param  array<string, int>  $source  The source's column and row key.
     * @param  array<int, int>  $upTo  The most it pays of some lines, by row key; any other up to what it owes.
     * @return int What it paid, in minor units.
     */
    private function allocate(array $lines, int $amount, array $source, array $upTo = []): int
    {
        $figures = $this->reader->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines));
        $owing = array_map(static fn (LineFigures $line): int => $line->owed(), $figures);
        $left = $amount;
        foreach ($lines as $line) {
            if ($left === 0) {
                break;
            }
            $part = min($left, $owing[$line->id] ?? 0, $upTo[$line->id] ?? PHP_INT_MAX);
            if ($part === 0) {
                continue;
            }
            $this->create(new PaymentAllocation, ['invoice_line_id' => $line->id, 'payment_id' => null, 'credit_id' => null, 'from_line_id' => null, ...$source, 'amount' => $part]);
            $owing[$line->id] -= $part;
            $left -= $part;
        }

        return $amount - $left;
    }

    /**
     * Whether each line is paid in full now, by row key.
     *
     * @param  list<InvoiceLine>  $lines  The lines.
     * @return array<int, bool>
     */
    private function paidInFullOf(array $lines): array
    {
        return array_map(static fn (LineFigures $line): bool => $line->paidInFull, $this->reader->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines)));
    }

    /**
     * Run the handler of each line that is paid in full now and was not before the write, but a line of an
     * invoice an import brought (MIG-23): it names a record of its source, not one here, and what it was
     * for was carried out there.
     *
     * @param  list<InvoiceLine>  $lines  The lines the write touched, in order.
     * @param  array<int, bool>  $before  Whether each was paid in full before it, by row key; a line left out
     *                                    was not.
     * @param  ?Payment  $payment  The payment that paid them in full; null for anything else.
     *
     * @throws PaidLineHandlerFailed When a handler throws.
     */
    private function runPaidInFull(array $lines, array $before, ?Payment $payment): void
    {
        $after = $this->reader->figures(array_values(array_unique(array_map(static fn (InvoiceLine $line): int => $line->id, $lines))));
        $invoices = [];
        foreach ($lines as $line) {
            if (($before[$line->id] ?? false) || ! ($after[$line->id] ?? null)?->paidInFull) {
                continue;
            }
            $handler = $this->handlers->of($line->type);
            if ($handler === null) {
                continue;
            }
            $invoice = $invoices[$line->invoice_id] ??= Invoice::query()->whereKey($line->invoice_id)->firstOrFail();
            if ($invoice->brought_by_import) {
                continue;
            }
            try {
                $handler->handlePaid(new PaidLine($line, $invoice, $payment));
            } catch (\Throwable $thrown) {
                throw new PaidLineHandlerFailed($line, "The handler of a {$line->type->value} line paid in full threw: {$thrown->getMessage()}", $thrown);
            }
        }
    }

    /**
     * Give back as credit what was paid of a line just voided beyond what it now stands at: from what paid
     * it last first, a credit for each payment, line that gives back or payer's credit, each naming the line
     * and, where a payment or a line paid it, that one. Each credit goes to who paid: a payment's to the
     * payment's payer, credit spent to the payer whose credit it was, and a line that gives back to the
     * payer the invoice was raised for (MEM-2). What a refund gave back, or an earlier void, is not given again.
     *
     * @param  Person  $payer  Who the invoice was raised for.
     * @param  InvoiceLine  $line  The line.
     */
    private function giveBack(Person $payer, InvoiceLine $line): void
    {
        $figures = $this->reader->figures([$line->id])[$line->id];
        $excess = $figures->paid - $figures->refunded - $figures->charged();
        if ($excess <= 0) {
            return;
        }
        $allocations = PaymentAllocation::query()->where('invoice_line_id', $line->id)->orderBy('id')->get();
        $creditPayers = Credit::query()->whereIn('id', $allocations->pluck('credit_id')->filter()->all())->pluck('payer_person_id', 'id')->all();
        $left = [];
        $newest = [];
        foreach ($allocations as $allocation) {
            $source = self::sourceOf($allocation->payment_id, $allocation->from_line_id, $allocation->credit_id === null ? null : (int) ($creditPayers[$allocation->credit_id] ?? 0));
            $left[$source] = ($left[$source] ?? 0) + $allocation->amount;
            $newest[$source] = $allocation->id;
        }
        foreach (Credit::query()->where('given_back_of_line_id', $line->id)->get() as $given) {
            $source = self::sourceOf($given->from_payment_id, $given->from_line_id, $given->payer_person_id);
            $left[$source] = ($left[$source] ?? 0) - $given->amount;
        }
        $refunded = RefundLine::query()->where('refund_lines.invoice_line_id', $line->id)->join('refunds', 'refunds.id', '=', 'refund_lines.refund_id')
            ->selectRaw('refunds.payment_id, sum(refund_lines.amount) as amount')->groupBy('refunds.payment_id')->pluck('amount', 'payment_id')->all();
        foreach ($refunded as $paymentKey => $amount) {
            $source = self::sourceOf((int) $paymentKey, null, null);
            $left[$source] = ($left[$source] ?? 0) - (int) $amount;
        }
        $paymentPayers = Payment::query()->whereIn('id', $allocations->pluck('payment_id')->filter()->all())->pluck('payer_person_id', 'id')->all();
        arsort($newest);
        foreach (array_keys($newest) as $source) {
            $part = min($excess, max(0, $left[$source] ?? 0));
            if ($part === 0) {
                continue;
            }
            [$type, $key] = explode(':', $source);
            $to = match ($type) {
                'payment' => (int) ($paymentPayers[(int) $key] ?? $payer->id),
                'credit' => (int) $key,
                default => $payer->id,
            };
            $this->create(new Credit, ['payer_person_id' => $to, 'amount' => $part, 'currency' => $this->reader->currency(), 'reason' => "Credit from a voided line: {$line->words}", 'from_payment_id' => $type === 'payment' ? (int) $key : null, 'from_line_id' => $type === 'line' ? (int) $key : null, 'given_back_of_line_id' => $line->id, 'awaiting_decision' => false, 'brought_by_import' => false]);
            $excess -= $part;
            if ($excess === 0) {
                return;
            }
        }
    }

    /**
     * Give back as credit what credit spent paid of a line just voided whole, to each payer whose credit it
     * was, a credit for each that names the line, less what was given back of it before.
     *
     * @param  InvoiceLine  $line  The line.
     */
    private function creditSpentBack(InvoiceLine $line): void
    {
        $spent = [];
        foreach (PaymentAllocation::query()->where('invoice_line_id', $line->id)->whereNotNull('credit_id')->get() as $allocation) {
            $payerKey = (int) Credit::query()->whereKey($allocation->credit_id)->value('payer_person_id');
            $spent[$payerKey] = ($spent[$payerKey] ?? 0) + $allocation->amount;
        }
        foreach ($spent as $payerKey => $amount) {
            $before = (int) Credit::query()->where('given_back_of_line_id', $line->id)->where('payer_person_id', $payerKey)->whereNull('from_payment_id')->whereNull('from_line_id')->sum('amount');
            if ($amount - $before > 0) {
                $this->create(new Credit, ['payer_person_id' => $payerKey, 'amount' => $amount - $before, 'currency' => $this->reader->currency(), 'reason' => "Credit from a voided line: {$line->words}", 'from_payment_id' => null, 'from_line_id' => null, 'given_back_of_line_id' => $line->id, 'awaiting_decision' => false, 'brought_by_import' => false]);
            }
        }
    }

    /**
     * The key of what paid part of a line: a payment, a line that gives back, or the credit of one payer.
     *
     * @param  ?int  $paymentKey  The payment's row key, where a payment paid it.
     * @param  ?int  $lineKey  The row key of the line that gives back, where one paid it.
     * @param  ?int  $creditPayerKey  The row key of the payer whose credit paid it, where credit did.
     */
    private static function sourceOf(?int $paymentKey, ?int $lineKey, ?int $creditPayerKey): string
    {
        return match (true) {
            $paymentKey !== null => "payment:{$paymentKey}",
            $lineKey !== null => "line:{$lineKey}",
            default => 'credit:'.($creditPayerKey ?? 0),
        };
    }

    /**
     * The refusal of an adjustment the line cannot take; null where it can. A void takes no more than the line
     * less what voids took, and where a later line gave back part of it, no more than what it charges after its
     * voids and amounts waived less what that later line took (PAY-42, PAY-16).
     *
     * @param  LineFigures  $figures  What the line comes to now.
     * @param  LedgerAdjustmentType  $type  A void, or an amount waived.
     * @param  int  $amount  How much, in minor units.
     * @param  string  $currency  The invoice's currency.
     */
    private function adjustmentRefusal(LineFigures $figures, LedgerAdjustmentType $type, int $amount, string $currency): ?Refusal
    {
        if ($figures->total < 0 || $figures->void) {
            return new Refusal(RefusalCode::NothingOwed, 'That line is a credit or is already void, so there is nothing on it to void or waive.', 'The line is below nothing or was voided whole.');
        }
        // A void takes what the line charges back, so where a later line gave back part of it the most is what
        // it charges less that: what was waived is not charged, and is never given back a second time.
        $most = max(0, match (true) {
            $type === LedgerAdjustmentType::Waive => $figures->owed(),
            $figures->credited > 0 => $figures->charged() - $figures->credited,
            default => $figures->total - $figures->voided,
        });
        if ($amount <= $most) {
            return null;
        }
        $words = LedgerAmounts::words(new Money($most, $currency));
        if ($type === LedgerAdjustmentType::Waive) {
            return new Refusal(RefusalCode::NothingOwed, "Only {$words} is owed on that line. To return what was paid, use a refund or a void.", "The line owes {$most}; an amount waived forgives no more than is owed.", ['amount' => "At most {$most}."]);
        }
        if ($figures->credited > 0) {
            $credited = LedgerAmounts::words(new Money($figures->credited, $currency));

            return new Refusal(RefusalCode::NothingOwed, "Only {$words} is left of that line to void: a later line gave back {$credited} of it already.", "The line has {$most} that is neither voided nor given back by a later line ({$figures->credited}); a void takes no more.", ['amount' => "At most {$most}."]);
        }

        return new Refusal(RefusalCode::NothingOwed, "Only {$words} is left of that line to void.", "The line has {$most} that is not voided; a void takes no more.", ['amount' => "At most {$most}."]);
    }

    /**
     * What is left of each credit a payment left to take back, by the credit's row key, the oldest first
     * ({@see LedgerReader::creditsOf()}).
     *
     * @param  Payment  $payment  The payment.
     * @return array<int, int> In minor units; a credit with nothing left is left out.
     */
    private function creditLeftOf(Payment $payment): array
    {
        $left = [];
        foreach ($this->reader->creditsOf($payment) as ['credit' => $credit, 'left' => $room]) {
            if ($room > 0) {
                $left[$credit->id] = $room;
            }
        }

        return $left;
    }

    /**
     * Write what a refund takes back of a payment's credit, the oldest credit first, a row for each.
     *
     * @param  Refund  $refund  The refund.
     * @param  array<int, int>  $credits  What is left of each credit, by row key, the oldest first.
     * @param  int  $amount  What it takes in all, in minor units, no more than they hold.
     */
    private function takeCredit(Refund $refund, array $credits, int $amount): void
    {
        foreach ($credits as $creditKey => $room) {
            if ($amount === 0) {
                return;
            }
            $part = min($room, $amount);
            $this->create(new RefundCredit, ['refund_id' => $refund->id, 'credit_id' => $creditKey, 'amount' => $part]);
            $amount -= $part;
        }
    }

    /**
     * A refund's row.
     *
     * @param  Payment  $payment  The payment it gives back of.
     * @param  string  $reference  The system's own reference for it.
     * @param  string  $reason  Why.
     * @param  ActedBy  $by  Who made it: the admin, the integration key, or the system.
     * @param  ?int  $disputeKey  The dispute it answers; null for none.
     * @param  int  $unapplied  What of it nothing could take, in minor units.
     * @param  ?string  $givenBackOn  The day it went back, where an admin recorded it by hand or an import brought it.
     * @param  bool  $brought  Whether an import brought it.
     */
    private function refundRow(Payment $payment, string $reference, string $reason, ActedBy $by, ?int $disputeKey, int $unapplied, ?string $givenBackOn, bool $brought = false): Refund
    {
        return $this->create(new Refund, [
            'payment_id' => $payment->id,
            'reference' => $reference,
            'reason' => $reason,
            ...$this->keyColumns->columns($by, 'refunds', 'made'),
            'dispute_id' => $disputeKey,
            'unapplied_amount' => $unapplied,
            'given_back_on' => $givenBackOn,
            'brought_by_import' => $brought,
        ]);
    }

    /**
     * Announce a refund, and push the job that tells its payer where asked.
     *
     * @param  Refund  $refund  The refund.
     * @param  Payment  $payment  Its payment.
     * @param  Person  $payer  The payment's payer.
     * @param  bool  $tell  Whether the payer is told.
     */
    private function refunded(Refund $refund, Payment $payment, Person $payer, bool $tell): void
    {
        $this->hooks->announce(HookName::PaymentRefunded, ['paymentId' => $payment->public_id, 'refundId' => $refund->public_id, 'personId' => $payer->public_id]);
        if ($tell) {
            $this->jobs->dispatch(new SendLedgerNotice(LedgerNotices::REFUND_MADE, $refund->public_id));
        }
    }

    /**
     * Take the ledger lock of every payer of some lines, and of some more payers, in the order of their keys,
     * for the transaction (PAY-16): who each line's invoice was raised for, who pays it now, and each
     * who paid the line by a payment or by credit. Every way of giving money back of a line reads what it
     * still stands at under this lock, so a void, a refund and a later line that gives back part of it never
     * overlap, whoever's ledger each writes. Then each payer's row, in the same order, under a shared lock,
     * but for one, which a payment is recorded for, taken as a write that changes the person takes it (`for
     * no key update`). Called inside a transaction; a lock taken already is taken again at no cost.
     *
     * @param  list<InvoiceLine>  $lines  The lines.
     * @param  list<int>  $payerKeys  The row keys of more payers to lock with them.
     * @param  ?int  $forChangeKey  The row key of the one payer whose row is taken for a change; null for none.
     *
     * @throws PayerNoLongerStands When one of them was merged into another person, or is not on file.
     * @throws \RuntimeException When another write of their rows holds a lock past the wait.
     */
    public function lockPayersOf(array $lines, array $payerKeys = [], ?int $forChangeKey = null): void
    {
        // Every ledger lock first, then every payer's row: the one order (see the class's comment).
        foreach ($this->lockLedgersOf($lines, $payerKeys) as $key) {
            $this->standing($key, $key === $forChangeKey);
        }
    }

    /**
     * Take the ledger lock of every payer of some lines, and of some more payers, in the order of their keys,
     * for the transaction, and no row: the first half of {@see lockPayersOf()}, for a writer that holds rows
     * of its own (a person, a membership, a household) and must take these before them. The writer then
     * calls {@see lockPayersOf()} with the same lines and payers, which takes these again at no cost and
     * reads each payer's row. Called inside a transaction.
     *
     * @param  list<InvoiceLine>  $lines  The lines.
     * @param  list<int>  $payerKeys  The row keys of more payers.
     * @return list<int> The payers' row keys, in order.
     *
     * @throws \RuntimeException When another write of their rows holds a lock past the wait.
     */
    public function lockLedgersOf(array $lines, array $payerKeys = []): array
    {
        $keys = $this->payerKeysOfLines($lines, $payerKeys);
        foreach ($keys as $key) {
            $this->takeLedgerLock($key);
        }

        return $keys;
    }

    /**
     * Take the payment-methods lock of a payer this transaction orders a charge of, or may, for the
     * transaction: the step before the ledger locks in the one order (see the class's comment), since
     * ordering a charge takes it ({@see PaymentMethods::personLock()}). Called inside a transaction, before
     * any ledger lock or row; a lock taken already is taken again at no cost.
     *
     * @param  int  $payerKey  The row key of the payer charged.
     *
     * @throws \RuntimeException When another write of their charges holds the lock past the wait.
     */
    public function lockToCharge(int $payerKey): void
    {
        if (! $this->locks->acquireForTransaction(PaymentMethods::personLock($payerKey), self::LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another order of this payer\'s charges is taking too long.');
        }
    }

    /**
     * The row keys of every payer of some lines, and of some more payers, in the order of their keys, each
     * once: whose ledger locks and rows {@see lockPayersOf()} takes.
     *
     * @param  list<InvoiceLine>  $lines  The lines.
     * @param  list<int>  $payerKeys  The row keys of more payers.
     * @return list<int>
     */
    private function payerKeysOfLines(array $lines, array $payerKeys = []): array
    {
        $keys = $payerKeys;
        foreach ($lines as $line) {
            $keys = [...$keys, ...$this->payerKeysOf($line)];
        }
        $keys = array_values(array_unique($keys));
        sort($keys);

        return $keys;
    }

    /**
     * The row keys of everyone whose ledger rows a giving back of a line may write: who its invoice was
     * raised for, who pays it now, and each who paid it by a payment or by credit, since what a void gives
     * back goes to each of them.
     *
     * @param  InvoiceLine  $line  The line.
     * @return list<int>
     */
    private function payerKeysOf(InvoiceLine $line): array
    {
        $invoice = Invoice::query()->whereKey($line->invoice_id)->firstOrFail();
        $paidBy = PaymentAllocation::query()->where('invoice_line_id', $line->id)->whereNotNull('payment_id')->pluck('payment_id')->all();
        $spentFrom = PaymentAllocation::query()->where('invoice_line_id', $line->id)->whereNotNull('credit_id')->pluck('credit_id')->all();

        return array_values([
            $invoice->payer_person_id,
            $invoice->presentPayerKey(),
            ...array_map(static fn (mixed $key): int => (int) $key, Payment::query()->whereIn('id', $paidBy)->pluck('payer_person_id')->all()),
            ...array_map(static fn (mixed $key): int => (int) $key, Credit::query()->whereIn('id', $spentFrom)->pluck('payer_person_id')->all()),
        ]);
    }

    /**
     * The parts of a refund recorded by hand that names its lines (PAY-10): each a line the payment paid,
     * and no more than is left of it to give back, less what refunds on their way hold of it, of this
     * payment and of the line, as an ordered refund checks them. So the whole amount is taken from these
     * lines and none spills onto another.
     *
     * @param  Payment  $payment  The payment.
     * @param  list<InvoiceLine>  $paid  The lines the payment paid.
     * @param  list<array{lineId: string, amount: int}>  $lines  What went back of each, by the line's public id.
     * @return list<RefundPart>|Refusal A refusal with code `unknownReference` for a line the payment did
     *                                  not pay, or `refundTooLarge` for more than is left of one.
     */
    private function namedRefundParts(Payment $payment, array $paid, array $lines): array|Refusal
    {
        $byId = [];
        foreach ($paid as $line) {
            $byId[$line->public_id] = $line;
        }
        $parts = [];
        foreach ($lines as $place => $named) {
            $line = $byId[$named['lineId']] ?? null;
            if ($line === null) {
                return new Refusal(RefusalCode::UnknownReference, 'That line is not one this payment paid.', 'A refund gives back only of the lines its payment paid.', ["lines.{$place}.lineId" => 'Not a line this payment paid.']);
            }
            $standing = $this->reader->figures([$line->id])[$line->id]->standing();
            $room = max(0, min($this->leftToRefund($payment, $line) - $this->underWay->getHeldForPayment($payment, $line), $standing - $this->underWay->getHeld($line)));
            if ($named['amount'] > $room) {
                return new Refusal(RefusalCode::RefundTooLarge, 'That is more than is left of the payment to refund.', 'What may go back of a line is what the payment paid of it, less what refunds, voids and refunds under way gave back or hold.', ["lines.{$place}.amount" => 'At most '.$room.'.']);
            }
            $parts[] = new RefundPart($line, $named['amount']);
        }

        return $parts;
    }

    /**
     * What is left of a payment's pay of one line to give back: what it paid of the line, less what
     * refunds of it and voids of the line gave back of that, and never more than the line still stands at
     * ({@see LineFigures::standing()}, PAY-16, PAY-42).
     *
     * @param  Payment  $payment  The payment.
     * @param  InvoiceLine  $line  The line.
     */
    private function leftToRefund(Payment $payment, InvoiceLine $line): int
    {
        $paid = (int) PaymentAllocation::query()->where('payment_id', $payment->id)->where('invoice_line_id', $line->id)->sum('amount');
        $refunded = (int) RefundLine::query()->where('invoice_line_id', $line->id)
            ->whereIn('refund_id', Refund::query()->select('id')->where('payment_id', $payment->id))->sum('amount');
        $givenBack = (int) Credit::query()->where('given_back_of_line_id', $line->id)->where('from_payment_id', $payment->id)->sum('amount');
        $figures = $this->reader->figures([$line->id])[$line->id];

        return min($paid - $refunded - $givenBack, $figures->standing());
    }

    /**
     * Write what a refund gives back of one line: of each tax its share of all that refunds and the later
     * lines that give back part of it have given back of the line, of any payment, this part included,
     * rounded half up, less what every earlier refund and those lines' own tax rows gave back of that tax;
     * and the rest of the part as the line's price. So a line given back in parts, by refunds of several
     * payments that paid it, or by a change of plan's credit line and a refund, gives back each tax to the
     * minor unit, as it was charged (PAY-69).
     *
     * @param  Refund  $refund  The refund.
     * @param  InvoiceLine  $line  The line.
     * @param  Money  $amount  What goes back of it, tax included, in the payment's currency.
     */
    private function refundLine(Refund $refund, InvoiceLine $line, Money $amount): void
    {
        $taxes = InvoiceLineTax::query()->where('invoice_line_id', $line->id)->orderBy('position')->get()->all();
        $total = $line->amount + array_sum(array_map(static fn (InvoiceLineTax $tax): int => $tax->amount, $taxes));
        $earlier = RefundLine::query()->where('invoice_line_id', $line->id)->where('refund_id', '!=', $refund->id)->get();
        $figures = $this->reader->figures([$line->id])[$line->id];
        $creditedTaxes = $this->creditedTaxes($line);
        $givenBack = new Money((int) $earlier->sum('amount'), $amount->currency)->plus(new Money($figures->credited, $amount->currency))->plus($amount);
        $price = $amount;
        foreach ($taxes as $tax) {
            $before = new Money((int) $earlier->where('invoice_line_tax_id', $tax->id)->sum('amount'), $amount->currency)->plus(new Money($creditedTaxes[$tax->name] ?? 0, $amount->currency));
            $back = RefundShares::share($givenBack, $tax->amount, $total)->minus($before);
            if ($back->amount <= 0) {
                continue;
            }
            $price = $price->minus($back);
            $this->create(new RefundLine, ['refund_id' => $refund->id, 'invoice_line_id' => $line->id, 'invoice_line_tax_id' => $tax->id, 'amount' => $back->amount]);
        }
        if ($price->amount > 0) {
            $this->create(new RefundLine, ['refund_id' => $refund->id, 'invoice_line_id' => $line->id, 'invoice_line_tax_id' => null, 'amount' => $price->amount]);
        }
    }

    /**
     * What the later lines that give back part of a line returned of each of its taxes, by the tax's name:
     * their own tax rows, of each such line not voided. A line that gives back is voided only whole.
     *
     * @param  InvoiceLine  $line  The line.
     * @return array<string, int> In minor units, above nothing.
     */
    private function creditedTaxes(InvoiceLine $line): array
    {
        $givers = array_values(InvoiceLine::query()->where('gives_back_of_line_id', $line->id)->pluck('id')->map(static fn (mixed $key): int => (int) $key)->all());
        $figures = $this->reader->figures($givers);
        $standing = array_values(array_filter($givers, static fn (int $key): bool => ! $figures[$key]->void));
        $returned = [];
        foreach (InvoiceLineTax::query()->whereIn('invoice_line_id', $standing)->get() as $tax) {
            $returned[$tax->name] = ($returned[$tax->name] ?? 0) - $tax->amount;
        }

        return $returned;
    }

    /**
     * The refusal of money taken here for an invoice an import brought that its source still bills (MIG-14):
     * the source bills it, so it is paid there, and there is no override.
     */
    private static function billedAtSourceRefusal(): Refusal
    {
        return new Refusal(RefusalCode::InChargeElsewhere, 'This invoice is billed by the system it was brought from, so it is paid there, not here.', 'An invoice an import brought takes no payment and no credit here while its source is on (MIG-14).');
    }

    /**
     * Refuse a payout the payer's credit does not cover.
     *
     * @param  Person  $payer  The payer.
     * @param  Money  $amount  The payout.
     */
    private function creditRefusal(Person $payer, Money $amount): ?Refusal
    {
        // What may be paid out is what may be spent: a credit an import brought is neither.
        $spendable = array_sum(array_map(static fn (array $credit): int => $credit['left'], $this->reader->creditsToSpend($payer)));
        $inCredit = new Money($spendable, $amount->currency);
        if ($amount->amount <= $inCredit->amount) {
            return null;
        }
        $words = LedgerAmounts::words($inCredit);

        return new Refusal(RefusalCode::NotEnoughCredit, "That is more than the {$words} this person has in credit.", "The payer has {$inCredit->amount} in credit.", ['amount' => "At most {$inCredit->amount}."]);
    }

    /**
     * Refuse an amount in another currency than the organization's.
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
     * Take the payer's ledger lock for the transaction, then read them again under a shared lock of their
     * row: the one order (see the class's comment). A merge takes both people's ledger locks before their
     * rows, so a write that meets a merge waits for it at the ledger lock and then finds its payer merged.
     *
     * @param  Person  $payer  The payer.
     *
     * @throws PayerNoLongerStands When the payer was merged into another person, or is not on file.
     * @throws \RuntimeException When another write of their rows holds the lock past the wait.
     */
    private function lock(Person $payer): void
    {
        $this->lockKey($payer->id);
    }

    /**
     * {@see lock()} a payer by row key.
     *
     * @param  int  $payerKey  The payer's row key.
     *
     * @throws PayerNoLongerStands When the payer was merged into another person, or is not on file.
     * @throws \RuntimeException When another write of their rows holds the lock past the wait.
     */
    private function lockKey(int $payerKey): void
    {
        $this->takeLedgerLock($payerKey);
        $this->standing($payerKey);
    }

    /**
     * Take a payer's ledger lock for the transaction, and no row.
     *
     * @param  int  $payerKey  The payer's row key.
     *
     * @throws \RuntimeException When another write of their rows holds the lock past the wait.
     */
    private function takeLedgerLock(int $payerKey): void
    {
        if (! $this->locks->acquireForTransaction(self::payerLock($payerKey), self::LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another write of this payer\'s ledger rows is taking too long.');
        }
    }

    /**
     * Read a payer again under a lock of their row, and check they still stand: a shared lock, or, for a
     * payment, the lock a write that changes the person takes (`for no key update`). A payment's handler
     * holds the payer that way under the ledger lock (a membership's term paid begins the account's billing
     * day), so a payment takes the row so at once, under its ledger lock: a void or a refund of the same
     * payer waits at that ledger lock and holds no share of the row the handler would wait for.
     *
     * @param  int  $payerKey  The payer's row key.
     * @param  bool  $forChange  Whether the row is taken as a write that changes the person takes it.
     *
     * @throws PayerNoLongerStands When the payer was merged into another person, or is not on file.
     */
    private function standing(int $payerKey, bool $forChange = false): void
    {
        $standing = Person::query()->whereKey($payerKey)->lock($forChange ? 'for no key update' : 'for share')->first();
        if ($standing === null || $standing->merged_into_person_id !== null) {
            throw new PayerNoLongerStands('The payer was merged into another person while the write was on its way.');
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
     * @template TModel of Invoice|InvoiceLine|InvoiceLinePriceChange|InvoiceLineTax|InvoiceAdjustment|Payment|PaymentAllocation|Credit|CreditRelease|CreditVoid|PaymentVoid|Refund|RefundLine|RefundCredit|CreditPayoutOrder|CreditPayout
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
