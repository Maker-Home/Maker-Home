<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Contracts\Agreements\Agreements;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Purchases\PurchaseMadeType;
use App\Jobs\Purchases\SendPurchaseNotice;
use App\Models\Checkouts\Checkout;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Purchases\PurchaseMade;
use App\Services\Agreements\AgreementBook;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Support\Agreements\SignatureToRecord;
use App\Support\Ledger\NewInvoice;
use App\Support\People\NewPerson;
use App\Support\Purchases\PlacedPurchase;
use App\Support\Purchases\PurchaseFacts;
use App\Support\Purchases\PurchaseMadeItem;
use App\Support\Purchases\PurchaseNotGiven;
use App\Support\Purchases\PurchaseTypes;
use App\Support\Purchases\PurchaseView;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;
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
 * lines; and the purchase is marked completed with what it made. Placing never refuses: where the type
 * throws or answers that it cannot give it, the savepoint is rolled back, the buyer is put on record (from
 * what was typed, with no sign-in, where none is), the payment is recorded to them whole as a credit
 * awaiting a decision, the purchase reads unfulfilled with the reason, and the buyer is told once. A
 * payment received is never rolled back.
 */
final readonly class PurchasePlacing
{
    /**
     * @param  ConnectionInterface  $database  The transaction and its savepoints.
     * @param  Purchases  $purchases  The purchases.
     * @param  PurchaseDetailsStore  $details  What was typed.
     * @param  PurchaseTypes  $types  Each type's part.
     * @param  Ledger  $ledger  Raises the invoice.
     * @param  LedgerReader  $reader  The invoice's lines and what each owes.
     * @param  Agreements  $agreements  Records the signatures.
     * @param  AgreementBook  $book  The versions signed.
     * @param  PersonRecords  $people  Puts a buyer on record in the last resort.
     * @param  MembershipDays  $days  The time now and today.
     * @param  Dispatcher  $jobs  Pushes the notice of the last resort.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionInterface $database,
        private Purchases $purchases,
        private PurchaseDetailsStore $details,
        private PurchaseTypes $types,
        private Ledger $ledger,
        private LedgerReader $reader,
        private Agreements $agreements,
        private AgreementBook $book,
        private PersonRecords $people,
        private MembershipDays $days,
        private Dispatcher $jobs,
        private LoggerInterface $log,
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
        $this->types->of($purchase->type)->lockForPlacing($this->purchases->facts($purchase));
    }

    /**
     * Place the purchase a charge that succeeded pays, inside the transaction that records it, before the
     * payment is recorded: the charge is given its payer and, where it was placed, its lines.
     *
     * @param  Charge  $charge  The charge, locked.
     * @return ?bool Null for a charge of no purchase; true where what it bought is made, so the payment pays
     *               the charge's lines; false where it is unfulfilled, so the payment is kept as a credit
     *               awaiting a decision.
     *
     * @throws \LogicException Outside a transaction.
     */
    public function placeForCharge(Charge $charge): ?bool
    {
        if ($this->database->transactionLevel() === 0) {
            throw new \LogicException('A purchase is placed inside the transaction that records its charge.');
        }
        $found = $this->purchaseOfCharge($charge);
        if ($found === null) {
            return null;
        }
        $purchase = $this->purchases->locked($found);
        if ($purchase->unfulfilled_reason !== null) {
            return false;
        }
        if ($purchase->completed_at !== null) {
            return true;
        }
        $facts = $this->purchases->facts($purchase);
        $placed = $this->tryPlacing($facts, $charge);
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
     * Complete a purchase with nothing to pay, in its own transaction: the type's locks, the purchase's,
     * every check of paying it, then placing it with no charge, and telling the type it was placed.
     *
     * @param  Purchase  $purchase  The purchase, its secret proven.
     * @return PurchaseView|Refusal A refusal with code `paymentNeeded` where it has something to pay;
     *                              `purchaseExpired`, `paymentUnderWay`, `agreementNeeded` or what its type
     *                              answers. One completed already is answered as it stands.
     */
    public function completeFree(Purchase $purchase): PurchaseView|Refusal
    {
        return $this->database->transaction(function () use ($purchase): PurchaseView|Refusal {
            if ($purchase->completed_at === null && $purchase->unfulfilled_reason === null) {
                $this->types->of($purchase->type)->lockForPlacing($this->purchases->facts($purchase));
            }
            $fresh = $this->purchases->locked($purchase);
            if ($fresh->completed_at !== null || $fresh->unfulfilled_reason !== null) {
                return $this->purchases->view($fresh);
            }
            if ($fresh->total_amount > 0) {
                return new Refusal(RefusalCode::PaymentNeeded, 'This has something to pay, so it is completed by paying it.', 'The purchase\'s total is above nothing: begin a checkout for it with startPurchaseCheckout.');
            }
            $refused = $this->purchases->refusalToPay($fresh);
            if ($refused !== null) {
                return $refused;
            }
            $facts = $this->purchases->facts($fresh);
            $placed = $this->tryPlacing($facts, null);
            if (! $placed instanceof Person) {
                $this->lastResort($facts, $placed, false);

                return $this->purchases->view($fresh);
            }
            $this->afterPlaced($fresh);

            return $this->purchases->view($fresh);
        });
    }

    /**
     * What follows a purchase's charge that was paid, once the payment is recorded, in that transaction:
     * the type is told it was placed, and what was typed is deleted.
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
        $this->types->of($purchase->type)->placed($this->purchases->facts($purchase));
        $this->details->delete($purchase);
    }

    /**
     * Have the type place a purchase under a savepoint, then record its signatures, raise its invoice,
     * give the charge its lines and mark it completed; or, where any of it throws or the type cannot give
     * it, roll the savepoint back.
     *
     * @param  PurchaseFacts  $facts  The purchase, locked.
     * @param  ?Charge  $charge  The charge that pays it, locked; null for one with nothing to pay.
     * @return Person|PurchaseNotGiven The payer where it was placed; why not otherwise.
     */
    private function tryPlacing(PurchaseFacts $facts, ?Charge $charge): Person|PurchaseNotGiven
    {
        try {
            return $this->database->transaction(function () use ($facts, $charge): Person|PurchaseNotGiven {
                $placed = $this->types->of($facts->purchase->type)->place($facts);
                if ($placed instanceof PurchaseNotGiven) {
                    return $placed;
                }
                $this->complete($facts, $placed, $charge);

                return $placed->payer;
            });
        } catch (\Throwable $thrown) {
            $facts->purchase->refresh();
            $this->log->error('A purchase\'s type failed while placing it', ['purchaseId' => $facts->purchase->public_id, 'thrown' => $thrown::class]);

            return new PurchaseNotGiven(null, 'What was bought could not be made.');
        }
    }

    /**
     * The steps after the type placed a purchase: its signatures, its invoice, the charge's lines, and
     * what it made.
     *
     * @param  PurchaseFacts  $facts  The purchase.
     * @param  PlacedPurchase  $placed  What the type made.
     * @param  ?Charge  $charge  The charge that pays it; null for none.
     *
     * @throws \LogicException When the type answers another number of things to bill than the purchase has lines, or the ledger refuses the invoice.
     */
    private function complete(PurchaseFacts $facts, PlacedPurchase $placed, ?Charge $charge): void
    {
        $purchase = $facts->purchase;
        if (count($placed->items) !== count($facts->lines)) {
            throw new \LogicException('A placed purchase answers one thing to bill for each of its lines.');
        }
        foreach ($facts->details === null ? [] : $facts->details->signatures as $signature) {
            $person = $placed->people[$signature->attendee] ?? null;
            $agreement = $this->book->find($signature->agreementKey);
            $version = $agreement === null ? null : $this->book->findVersion($agreement, $signature->versionNumber);
            if ($person === null || $version === null) {
                continue;
            }
            $guardian = $signature->attendee === 0 ? null : $placed->payer;
            $recorded = $this->agreements->record(new SignatureToRecord($version, $person, $signature->nameAsSigned, $placed->signingPlace, $guardian, $signature->signedAt));
            if ($recorded instanceof Refusal) {
                $this->log->warning('A signature kept with a purchase was not recorded', ['purchaseId' => $purchase->public_id, 'code' => $recorded->code->value]);
            }
        }
        $made = [];
        if ($facts->lines !== []) {
            $lines = [];
            foreach ($facts->lines as $position => $line) {
                $lines[] = Purchases::placedLine($line, $placed->items[$position]);
            }
            $invoice = $this->ledger->raise(new NewInvoice($placed->payer, $placed->invoiceType, $lines, $this->days->today(), originKey: 'purchase:'.$purchase->public_id, chargeOrdered: $charge !== null));
            if ($invoice instanceof Refusal) {
                throw new \LogicException("The ledger refused a purchase's invoice: {$invoice->devMessage}");
            }
            $purchase->invoice_id = $invoice->id;
            $made[] = new PurchaseMadeItem(PurchaseMadeType::Invoice, $invoice->public_id);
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
        $this->log->info('Purchase placed', ['purchaseId' => $purchase->public_id, 'made' => count($made) + count($placed->made)]);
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
     * The last resort of a purchase whose thing cannot be given: the buyer on record, the purchase
     * unfulfilled with its reason, what was typed deleted and, where money was taken, the buyer told.
     *
     * @param  PurchaseFacts  $facts  The purchase.
     * @param  PurchaseNotGiven  $notGiven  Why.
     * @param  bool  $paid  Whether money was taken for it.
     */
    private function lastResort(PurchaseFacts $facts, PurchaseNotGiven $notGiven, bool $paid = true): Person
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
        $this->details->delete($purchase);
        if ($paid) {
            $this->jobs->dispatch(new SendPurchaseNotice($purchase->public_id));
            $this->log->error('A purchase was paid and what it bought could not be given; the payment is kept as a credit awaiting a decision', ['purchaseId' => $purchase->public_id]);
        } else {
            $this->log->error('A purchase with nothing to pay could not be given', ['purchaseId' => $purchase->public_id]);
        }

        return $buyer;
    }
}
