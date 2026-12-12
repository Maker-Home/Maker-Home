<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Contracts\Agreements\AgreementRepository;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Purchases\PurchaseMadeType;
use App\Enums\Purchases\PurchaseState;
use App\Models\Checkouts\Checkout;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Purchases\PurchaseMade;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Pricing\DiscountRedemptions;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Ledger\NewInvoice;
use App\Support\People\NewPerson;
use App\Support\Purchases\CreditChanged;
use App\Support\Purchases\PlacedPurchase;
use App\Support\Purchases\PlacingFailed;
use App\Support\Purchases\PurchaseContext;
use App\Support\Purchases\PurchaseMadeItem;
use App\Support\Purchases\PurchaseRefused;
use App\Support\Purchases\PurchaseTypes;
use App\Support\Purchases\PurchaseView;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * Placing a purchase (docs/design.md PAY-2, AGR-2; decision 11 of the plan): making what it bought, in the
 * transaction that records its charge as succeeded, or in the one that completes it with nothing to pay.
 *
 * The type's own locks are taken before any payer's, then the purchase's. Its type's part places it under
 * a savepoint and answers the payer, each person and one thing to bill for each line; each signature kept
 * with the purchase is recorded for its person at the moment it was signed, a person other than the buyer
 * signed for by the buyer as their guardian; the invoice is raised to the payer from the purchase's own
 * lines, never priced again, so its total is the charge's amount; the charge is given its payer and its
 * lines; and the purchase is marked completed with what it made. A signature the purchase requires that
 * is refused, or whose version is gone, fails placing; any other such signature is said at error.
 *
 * A fault that passes, such as a deadlock, is not final. Where the type or a step after it throws on a try
 * that is not the last, placing throws {@see PlacingFailed}, so the whole transaction that records the
 * charge is rolled back and tried again; the worker tries it {@see TRIES} times in a row. Placing fails for
 * good only where the type answers that it cannot give it, or where it throws on the last try: then the
 * savepoint is rolled back, the buyer is put on record (from what was typed, with no sign-in, where none
 * is), the payment is recorded to them whole as a credit awaiting a decision, and the purchase reads
 * unfulfilled with the reason, which the ledger's one message to the payer tells them (PAY-24). A payment
 * received is never rolled back. A purchase canceled or run out before its payment arrived, as a charge
 * settled as not taken and later settled by hand as taken, is never placed: it ends unfulfilled the same
 * way, since its seat or its unit may be another's by then. A charge whose placing succeeded and whose
 * payment a handler of a paid line could not apply is recorded once more, by the worker, with nothing
 * placed, so a purchase is never both given and refunded. Each
 * failure is said at error with where it was thrown, and never with the words of a database's failure,
 * which can carry what was typed.
 *
 * A purchase with nothing to pay keeps nothing where it cannot be placed: no person, no record and no
 * change to it, so it stays open.
 */
final readonly class PurchasePlacing
{
    /** How many times in a row the recording of a purchase's charge that succeeded is tried, the last included. */
    public const int TRIES = 3;

    /** Why a purchase canceled or run out before its payment arrived is not placed. */
    public const string TIME_RAN_OUT = 'The time to pay ran out before the payment arrived.';

    /** Why a purchase whose placing threw on its last try, or whose payment no try could apply, is not given. */
    public const string NOT_CREATED = 'What was bought could not be created.';

    /** Why a purchase is not given where less of the credit it held could be spent as it was placed. */
    public const string CREDIT_CHANGED = 'Your credit changed before the payment arrived.';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction and its savepoints. Its default connection is asked at each call.
     * @param  Purchases  $purchases  The purchases.
     * @param  PurchaseDetailsStore  $details  What was typed.
     * @param  PurchaseTypes  $types  Each type's part.
     * @param  Ledger  $ledger  Raises the invoice.
     * @param  LedgerReader  $reader  The invoice's lines and what each owes.
     * @param  AgreementRepository  $agreements  Records the signatures.
     * @param  AgreementDocuments  $repository  The versions signed.
     * @param  PersonRepository  $people  Puts a buyer on record in the last resort.
     * @param  PurchasePrices  $prices  Claims the code kept with a purchase completed with nothing to pay.
     * @param  DiscountRedemptions  $redemptions  Gives a purchase's claim of a code its payer.
     * @param  MembershipDays  $days  The time now and today.
     * @param  LoggerInterface  $log  The log.
     * @param  PurchaseCredits  $credits  What of the buyer's credit comes off it, and what it holds.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Purchases $purchases,
        private PurchaseDetailsStore $details,
        private PurchaseTypes $types,
        private Ledger $ledger,
        private LedgerReader $reader,
        private AgreementRepository $agreements,
        private AgreementDocuments $repository,
        private PersonRepository $people,
        private PurchasePrices $prices,
        private DiscountRedemptions $redemptions,
        private MembershipDays $days,
        private LoggerInterface $log,
        private PurchaseCredits $credits,
    ) {}

    /**
     * The purchase a charge pays, through the checkout begun under its id; null for a charge of no purchase.
     *
     * @param  Charge  $charge  The charge.
     */
    public function purchaseOfCharge(Charge $charge): ?Purchase
    {
        if ($charge->payment_method_id !== null) {
            return null;
        }
        $key = Checkout::query()->where('charge_reference', $charge->public_id)->value('purchase_id');

        return is_int($key) ? $this->purchases->byKey($key) : null;
    }

    /**
     * Take the type's own locks for a purchase's charge that succeeded, before any payer's lock; nothing
     * for a charge of no purchase, or of one placed already.
     *
     * @param  Charge  $charge  The charge.
     */
    public function lockForCharge(Charge $charge): void
    {
        $purchase = $this->purchaseOfCharge($charge);
        if ($purchase === null || $purchase->completed_at !== null || $purchase->unfulfilled_reason !== null) {
            return;
        }
        $this->types->of($purchase->type)->lockForPlacing($this->purchases->getDetails($purchase));
    }

    /**
     * Place the purchase a charge that succeeded pays, inside the transaction that records it, before the
     * payment is recorded: the charge is given its payer and, where it was placed, its lines. A purchase
     * not completed that stands canceled or expired, as read before this charge's outcome is written, is not
     * placed and ends unfulfilled: its time to pay ran out. One still open while its charge is out is placed.
     *
     * @param  Charge  $charge  The charge, locked.
     * @param  int  $try  Which try this is, from 1, for the log.
     * @param  bool  $last  Whether it is the last try, on which a throw ends the purchase unfulfilled.
     * @param  bool  $placeNothing  Whether nothing is placed and the purchase ends unfulfilled, as what was
     *                              bought could not be created: for the recording after every try placed it
     *                              and a handler of its paid line threw on each.
     * @return ?bool Null for a charge of no purchase; true where what it bought is made, so the payment pays
     *               the charge's lines; false where it is unfulfilled, so the payment is kept as a credit
     *               awaiting a decision.
     *
     * @throws \LogicException Outside a transaction.
     * @throws PlacingFailed When placing throws on a try that is not the last, so the transaction is rolled back and tried again.
     */
    public function placeForCharge(Charge $charge, int $try, bool $last, bool $placeNothing = false): ?bool
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A purchase is placed inside the transaction that records its charge.');
        }
        $found = $this->purchaseOfCharge($charge);
        if ($found === null) {
            return null;
        }
        $purchase = $this->purchases->locked($found);
        if ($purchase->unfulfilled_reason !== null || $purchase->completed_at !== null) {
            // Another charge of it settled it first: this one's payment goes to the same payer.
            $payer = $purchase->unfulfilled_reason === null && $purchase->invoice_id !== null ? Invoice::query()->whereKey($purchase->invoice_id)->value('payer_person_id') : $purchase->buyer_person_id;
            if ($charge->person_id === null && is_int($payer)) {
                $charge->person_id = $payer;
                $charge->save();
            }

            return $purchase->unfulfilled_reason === null;
        }
        $facts = $this->purchases->getDetails($purchase);
        $placed = match (true) {
            $placeNothing => new PurchaseRefused(null, self::NOT_CREATED),
            in_array($this->purchases->stateOf($purchase), [PurchaseState::Canceled, PurchaseState::Expired], true) => new PurchaseRefused(null, self::TIME_RAN_OUT),
            default => $this->tryPlacing($facts, $charge, $try, $last),
        };
        if ($placed instanceof Person) {
            $charge->person_id = $placed->id;
            $charge->save();

            return true;
        }
        $buyer = $this->lastResort($facts, $placed);
        $charge->person_id = $buyer->id;
        $charge->save();

        return false;
    }

    /**
     * Complete a purchase with nothing to pay, in its own transaction: the type's locks, the purchase's, its
     * buyer's ledger lock, every check of paying it, then placing it with no charge, and telling the type it
     * was placed. Nothing to pay is a total of nothing, or one its buyer's credit covers (PAY-32): that credit
     * is kept as its hold and spent on its invoice as it is placed, and no checkout, charge or receipt is
     * made. Where it cannot be placed, the transaction is rolled back and nothing of it is kept.
     *
     * @param  Purchase  $purchase  The purchase, its secret proven.
     * @return PurchaseView|Refusal A refusal with code `paymentNeeded` where it has something to pay once the
     *                              buyer's credit comes off, priced without a discount code that no longer
     *                              holds, or where the code's use cannot be claimed; `notFound` for a buyer
     *                              merged into another person; `purchaseExpired`, `paymentUnderWay`, `agreementNeeded`
     *                              or what its type answers; `priceUnavailable` or `currencyRefused` where the
     *                              price quote refuses to price it without that code; `unavailable` where its
     *                              type answers that it cannot be given.
     *                              One completed already is answered as it stands.
     *
     * @throws PlacingFailed When placing throws, after the transaction is rolled back.
     */
    public function completeFree(Purchase $purchase): PurchaseView|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($purchase): PurchaseView|Refusal {
                $fresh = $this->lockToComplete($purchase);
                if ($fresh->completed_at !== null || $fresh->unfulfilled_reason !== null) {
                    return $this->purchases->view($fresh);
                }
                // The buyer's ledger lock first, before a code's, so what comes off of their credit stands.
                $credit = $this->credits->toApply($fresh);
                if ($credit instanceof Refusal) {
                    return $credit;
                }
                // A code that no longer holds is taken off first, so a purchase it made free is now one to pay.
                $refused = $this->purchases->refusalToPayFirst($fresh) ?? $this->prices->dropDeadCode($fresh);
                if ($refused !== null) {
                    return $refused;
                }
                $credit = $this->credits->toApply($fresh);
                if ($credit instanceof Refusal || $fresh->total_amount - $credit > 0) {
                    return $credit instanceof Refusal ? $credit : self::paymentNeeded();
                }
                $refused = $this->purchases->refusalToPay($fresh);
                if ($refused !== null) {
                    return $refused;
                }
                if ($this->prices->claim($fresh) !== null) {
                    return self::paymentNeeded();
                }
                // The buyer's credit covers it: it is kept as its hold, which placing it spends.
                $this->credits->hold($fresh, $credit);
                $placed = $this->tryPlacing($this->purchases->getDetails($fresh), null, 1, false);
                if (! $placed instanceof Person) {
                    throw new PlacingFailed('A purchase with nothing to pay could not be given.', $placed);
                }
                $this->afterPlaced($fresh);

                return $this->purchases->view($fresh);
            });
        } catch (PlacingFailed $failed) {
            if ($failed->notGiven === null) {
                throw $failed;
            }
            $purchase->refresh();
            $this->log->error('A purchase with nothing to pay could not be given, and nothing of it is kept', ['purchaseId' => $purchase->public_id]);

            return new Refusal(RefusalCode::Unavailable, 'This could not be completed. Nothing was charged.', 'The purchase\'s type answered that what it buys cannot be given now; the purchase stays as it was.');
        }
    }

    /**
     * Take the locks completing a purchase takes before anything else, in their order, for the open
     * transaction: its type's locks for placing what it buys, while it is not completed or ended unfulfilled,
     * then its own row. What completing it takes first, and what the check of that write's `If-Match` takes
     * (docs/design.md API-26).
     *
     * @param  Purchase  $purchase  The purchase.
     * @return Purchase The purchase as stored, its row locked.
     */
    public function lockToComplete(Purchase $purchase): Purchase
    {
        if ($purchase->completed_at === null && $purchase->unfulfilled_reason === null) {
            $this->types->of($purchase->type)->lockForPlacing($this->purchases->getDetails($purchase));
        }

        return $this->purchases->locked($purchase);
    }

    /**
     * The refusal of completing a purchase that has something to pay.
     */
    private static function paymentNeeded(): Refusal
    {
        return new Refusal(RefusalCode::PaymentNeeded, 'This has something to pay, so it is completed by paying it.', 'The purchase\'s total is above nothing, or a discount code it kept no longer holds: read it again and begin a checkout for it with startPurchaseCheckout.');
    }

    /**
     * What follows a purchase's charge that was paid, once the payment is recorded, in that transaction:
     * the type is told it was placed where it was, and what was typed is deleted. A purchase whose payment a
     * handler of a paid line could not apply was never left placed, so one placed was paid.
     *
     * @param  Checkout  $checkout  The checkout of the purchase, paid.
     */
    public function afterPaid(Checkout $checkout): void
    {
        $purchase = $this->purchases->byKey($checkout->purchase_id);
        if ($purchase === null) {
            return;
        }
        if ($purchase->completed_at !== null) {
            $this->afterPlaced($purchase);
        }
        $this->details->delete($purchase);
    }

    /**
     * Tell a purchase's type that it was placed, and delete what was typed.
     *
     * @param  Purchase  $purchase  The purchase, completed.
     */
    private function afterPlaced(Purchase $purchase): void
    {
        $this->types->of($purchase->type)->afterPlaced($this->purchases->getDetails($purchase));
        $this->details->delete($purchase);
    }

    /**
     * Have the type place a purchase under a savepoint, then record its signatures, raise its invoice,
     * give the charge its lines and mark it completed; or, where the type cannot give it, roll the savepoint
     * back. Where any of it throws, the savepoint is rolled back and the failure said at error; on a try
     * that is not the last it is thrown on, so the whole transaction is rolled back.
     *
     * @param  PurchaseContext  $facts  The purchase, locked.
     * @param  ?Charge  $charge  The charge that pays it, locked; null for one with nothing to pay.
     * @param  int  $try  Which try this is, from 1.
     * @param  bool  $last  Whether it is the last try, on which a throw is answered as not given.
     * @return Person|PurchaseRefused The payer where it was placed; why not otherwise.
     *
     * @throws PlacingFailed When it throws on a try that is not the last.
     */
    private function tryPlacing(PurchaseContext $facts, ?Charge $charge, int $try, bool $last): Person|PurchaseRefused
    {
        try {
            return $this->connections->connection()->transaction(function () use ($facts, $charge): Person|PurchaseRefused {
                $placed = $this->types->of($facts->purchase->type)->place($facts);
                if ($placed instanceof PurchaseRefused) {
                    return $placed;
                }
                $this->complete($facts, $placed, $charge);

                return $placed->payer;
            });
        } catch (CreditChanged $changed) {
            // Less of the credit it held could be spent: nothing of it is given, whatever the try.
            $facts->purchase->refresh();
            $this->log->error('A purchase\'s buyer had less of the credit it held as it was placed, so it is not given', ['purchaseId' => $facts->purchase->public_id, 'held' => $changed->held, 'spent' => $changed->spent]);

            return new PurchaseRefused(null, self::CREDIT_CHANGED);
        } catch (\Throwable $thrown) {
            $facts->purchase->refresh();
            $this->log->error('A purchase\'s type failed while placing it', ['purchaseId' => $facts->purchase->public_id, 'try' => $try, 'last' => $last, ...self::whereThrown($thrown)]);
            if (! $last) {
                throw new PlacingFailed('Placing a purchase threw, and it is tried again.', null, $thrown);
            }

            return new PurchaseRefused(null, self::NOT_CREATED);
        }
    }

    /**
     * What the log keeps of a failure: its class, file and line, the state a database's failure carries,
     * and the words only of a failure that is not the database's, since those carry what was typed.
     *
     * @param  \Throwable  $thrown  What was thrown.
     * @return array<string, int|string>
     */
    private static function whereThrown(\Throwable $thrown): array
    {
        $where = ['thrown' => $thrown::class, 'file' => $thrown->getFile(), 'line' => $thrown->getLine()];
        $database = false;
        $state = '';
        for ($cause = $thrown; $cause !== null; $cause = $cause->getPrevious()) {
            if (! $cause instanceof \PDOException) {
                continue;
            }
            $database = true;
            $given = $cause->errorInfo[0] ?? $cause->getCode();
            if ($state === '' && is_string($given)) {
                $state = $given;
            }
        }

        return $database ? [...$where, 'sqlState' => $state] : [...$where, 'message' => $thrown->getMessage()];
    }

    /**
     * The steps after the type placed a purchase: its signatures, its invoice from its own lines and then
     * the donation added, as each was priced, the credit it held spent on it, the charge's lines for what is
     * left, what it made, and its claim of a code given its payer.
     *
     * @param  PurchaseContext  $facts  The purchase.
     * @param  PlacedPurchase  $placed  What the type made.
     * @param  ?Charge  $charge  The charge that pays it; null for none.
     *
     * @throws \LogicException When the type answers another number of things to bill than the purchase has lines, or the ledger refuses the invoice.
     * @throws \RuntimeException When a signature the purchase requires is refused or names no version.
     * @throws CreditChanged When less of the credit it held could be spent than it held.
     */
    private function complete(PurchaseContext $facts, PlacedPurchase $placed, ?Charge $charge): void
    {
        $purchase = $facts->purchase;
        if (count($placed->items) !== count($facts->lines)) {
            throw new \LogicException('A placed purchase answers one thing to bill for each of its lines.');
        }
        $this->recordSignatures($facts, $placed);
        $made = [];
        if ($facts->allLines() !== []) {
            $lines = [];
            foreach ($facts->lines as $position => $line) {
                $lines[] = Purchases::placedLine($line, $placed->items[$position]);
            }
            if ($facts->donation !== null) {
                $lines[] = $facts->donation;
            }
            $held = $this->credits->held($purchase);
            // An invoice its credit pays tells nobody it is raised, as one whose charge is ordered with it.
            $invoice = $this->ledger->raise(new NewInvoice($placed->payer, $placed->invoiceType, $lines, $this->days->today(), originKey: 'purchase:'.$purchase->public_id, chargeOrdered: $charge !== null || $held > 0));
            if ($invoice instanceof Refusal) {
                throw new \LogicException("The ledger refused a purchase's invoice: {$invoice->devMessage}");
            }
            $purchase->invoice_id = $invoice->id;
            $made[] = new PurchaseMadeItem(PurchaseMadeType::Invoice, $invoice->public_id);
            // The credit it held is spent first, its own hold not left out; the charge pays the rest.
            $spent = $held > 0 ? $this->ledger->spendCredit($invoice, $held, $purchase->id) : 0;
            if ($spent instanceof Refusal) {
                throw new \LogicException("The ledger refused to spend a purchase's credit: {$spent->devMessage}");
            }
            if ($spent < $held) {
                throw new CreditChanged($held, $spent);
            }
            if ($charge === null && $spent > 0 && $this->reader->view($invoice)->owed() === 0) {
                // Paid wholly by credit: the receipt a payment would send says so.
                $this->ledger->tellPaidWithCredit($invoice);
            }
            if ($charge !== null) {
                $this->giveLines($charge, $this->reader->linesOf($invoice));
            }
        }
        foreach ([...$made, ...$placed->made] as $position => $item) {
            (new PurchaseMade(['purchase_id' => $purchase->id, 'position' => $position, 'type' => $item->type, 'made_reference' => $item->id]))->save();
        }
        $purchase->buyer_person_id = $placed->people[0]->id;
        $purchase->completed_at = CarbonImmutable::instance($this->days->now());
        $purchase->save();
        $this->redemptions->givePayer(PurchasePrices::orderOf($purchase), $placed->payer);
        $this->log->info('Purchase placed', ['purchaseId' => $purchase->public_id, 'made' => count($made) + count($placed->made)]);
    }

    /**
     * Record each signature kept with a purchase for its person, at the moment it was signed. One the
     * purchase asks as required that is refused, that names no version, or whose person was not made
     * throws, so placing fails; any other such signature is said at error and left out.
     *
     * @param  PurchaseContext  $facts  The purchase.
     * @param  PlacedPurchase  $placed  What the type made.
     *
     * @throws \RuntimeException When a required signature is not recorded.
     */
    private function recordSignatures(PurchaseContext $facts, PlacedPurchase $placed): void
    {
        $required = [];
        foreach ($this->types->of($facts->purchase->type)->listRequiredAgreements($facts) as $asked) {
            if ($asked->required) {
                $required[$this->repository->agreementOf($asked->version)->public_id.':'.$asked->attendee] = true;
            }
        }
        foreach ($facts->details === null ? [] : $facts->details->signatures as $signature) {
            $person = $placed->people[$signature->attendee] ?? null;
            $agreement = $this->repository->find($signature->documentId);
            $version = $agreement === null ? null : $this->repository->findVersion($agreement, $signature->versionNumber);
            $recorded = null;
            if ($person !== null && $version !== null) {
                $guardian = $signature->attendee === 0 ? null : $placed->payer;
                $recorded = $this->agreements->recordSignature(new RecordSignatureRequest($version, $person, $signature->nameAsSigned, $placed->signingPlace, $guardian, $signature->signedAt));
                if (! $recorded instanceof Refusal) {
                    continue;
                }
            }
            $context = ['purchaseId' => $facts->purchase->public_id, 'documentId' => $signature->documentId, 'attendee' => $signature->attendee, 'code' => $recorded?->code->value];
            if (isset($required[$signature->documentId.':'.$signature->attendee])) {
                throw new \RuntimeException("A signature the purchase requires was not recorded: {$signature->documentId} for attendee {$signature->attendee}, ".($recorded === null ? 'with no version or person' : 'refused '.$recorded->code->value).'.');
            }
            $this->log->error('A signature kept with a purchase was not recorded', $context);
        }
    }

    /**
     * Give a purchase's charge the lines of its invoice, each for what it owes.
     *
     * @param  Charge  $charge  The charge.
     * @param  list<InvoiceLine>  $lines  The invoice's lines.
     */
    private function giveLines(Charge $charge, array $lines): void
    {
        $figures = $this->reader->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines));
        $position = 0;
        foreach ($lines as $line) {
            $owed = isset($figures[$line->id]) ? $figures[$line->id]->owed() : 0;
            if ($owed > 0) {
                (new ChargeLine(['charge_id' => $charge->id, 'invoice_line_id' => $line->id, 'position' => $position++, 'amount' => $owed]))->save();
            }
        }
    }

    /**
     * The last resort of a paid purchase whose thing cannot be given: the buyer on record, the purchase
     * unfulfilled with its reason, and what was typed deleted. The ledger tells the buyer, with that reason,
     * when it records the payment.
     *
     * @param  PurchaseContext  $facts  The purchase.
     * @param  PurchaseRefused  $notGiven  Why.
     */
    private function lastResort(PurchaseContext $facts, PurchaseRefused $notGiven): Person
    {
        $purchase = $facts->purchase;
        $buyer = $notGiven->buyer ?? $facts->buyer;
        if ($buyer === null) {
            $name = $facts->details?->name;
            $buyer = $this->people->create(new NewPerson($name === null || trim($name) === '' ? 'Buyer' : $name, email: $facts->details?->email));
        }
        $purchase->buyer_person_id = $buyer->id;
        $purchase->unfulfilled_reason = $notGiven->reason;
        $purchase->save();
        $this->redemptions->givePayer(PurchasePrices::orderOf($purchase), $buyer);
        $this->details->delete($purchase);
        $this->log->error('A purchase was paid and what it bought could not be given; the payment is kept as a credit awaiting a decision', ['purchaseId' => $purchase->public_id]);

        return $buyer;
    }
}
