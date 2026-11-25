<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\NamedLock;
use App\Contracts\People\AddressOnFile;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddresses;
use App\Contracts\Purchases\PurchaseType;
use App\Contracts\SignInPages\SetUpLinks;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\People\SignInAddressOutcome;
use App\Enums\Purchases\PurchaseMadeType;
use App\Enums\Purchases\PurchaseType as PurchaseTypeValue;
use App\Models\Items\Item;
use App\Models\Items\ItemPrice;
use App\Models\Items\ItemPurchase;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Services\Purchases\Purchases;
use App\Support\Ledger\DueItem;
use App\Support\People\NewPerson;
use App\Support\Purchases\AskedAgreement;
use App\Support\Purchases\PlacedPurchase;
use App\Support\Purchases\PurchaseFacts;
use App\Support\Purchases\PurchaseMadeItem;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * An item as a type of purchase (docs/design.md POR-20, PAY-18, PAY-24): what the items part answers the
 * purchases part for it, added to the registry of types from its service provider. It asks no agreement,
 * and refuses payment once the item is no longer sold by purchase or its price no longer offered.
 *
 * Placing it, in the payment's own transaction, puts a visitor on record from the name and email typed,
 * with no sign-in, as a seat bought by a visitor does. A visitor who buys at a recurring price, a donation
 * or any other item (SVC-2), is given the email typed as their first sign-in address, not yet confirmed,
 * and the job that sends their set-up link is pushed, as joining does, so they can sign in and stop it from
 * the portal; where another record took that address in the meantime, it is theirs for messages alone and
 * no link is sent. A visitor's recurring price is refused while its address is on file, as joining refuses
 * one (MEM-4), and while another visitor's recurring purchase of the same address has a charge not yet
 * settled (`paymentUnderWay`), which a lock on that address keeps to one at a time, so two of them paid at
 * once never leave the second giver with a renewing card and no sign-in. A price paid once takes no lock,
 * looks nothing up and gives no sign-in. A price paid once is one line whose record is the
 * item, and holds nothing. A recurring price makes the recurring item, held and paid for by the buyer and
 * counted from the day the purchase worked out, and its line is the recurring item's: the payment records
 * its first span, and the card entered is saved as joining saves it, so it renews by itself. Every line of
 * a donation is of the type `donation`, and its receipt follows its line paid ({@see DonationReceipts}).
 */
final readonly class ItemPurchaseType implements PurchaseType
{
    /** The most characters a statement's line holds. */
    private const int DESCRIPTION_LENGTH = 200;

    /** How long the lock of one address's recurring purchases is waited for, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  RecurringItems  $recurringItems  Makes the recurring item.
     * @param  PersonRecords  $people  Puts a visitor on record.
     * @param  SignInAddresses  $signInAddresses  Gives a visitor who gives a recurring donation a first sign-in address.
     * @param  SetUpLinks  $setUpLinks  That visitor's set-up link.
     * @param  AddressOnFile  $onFile  Whether a visitor's address for a recurring price is on file.
     * @param  Purchases  $purchases  Whether another purchase's charge is under way.
     * @param  NamedLock  $locks  One visitor's recurring purchase of an address paid at a time.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private RecurringItems $recurringItems,
        private PersonRecords $people,
        private SignInAddresses $signInAddresses,
        private SetUpLinks $setUpLinks,
        private AddressOnFile $onFile,
        private Purchases $purchases,
        private NamedLock $locks,
        private LoggerInterface $log,
    ) {}

    /**
     * Whether the item can still be sold: it is still sold by purchase, to anyone, and its price is still
     * offered; and, for a visitor's recurring price, its address is not on file (MEM-4) and no other
     * visitor's recurring purchase of the same address has a charge not yet settled. Asked before a checkout
     * is begun and again in the transaction that orders the charge, under the lock of the address, so a
     * purchase opened before the item was taken off offer, or before the address came on file, is charged
     * nothing, and of two such purchases paid at once only the first is charged.
     *
     * @param  PurchaseFacts  $purchase  The purchase.
     * @return ?Refusal A refusal with code `itemNotOffered`, `accountExists` or `paymentUnderWay`; null where
     *                  it can be sold.
     */
    #[\Override]
    public function refusalNow(PurchaseFacts $purchase): ?Refusal
    {
        $record = ItemPurchase::query()->where('purchase_id', $purchase->purchase->id)->first();
        $price = $record === null ? null : ItemPrice::query()->whereKey($record->item_price_id)->first();
        $item = $price === null ? null : Item::query()->whereKey($price->item_id)->first();
        if ($price !== null && $price->offered && $item !== null && ItemPurchases::sold($item)) {
            $email = $purchase->details?->email;
            $visitorRecurs = $purchase->buyer === null && $price->term->recurs() !== null;
            if ($visitorRecurs && $email !== null && $this->onFile->recordsOf($email) !== []) {
                return self::accountExists();
            }
            if ($visitorRecurs && $this->anotherUnderWay($purchase->purchase)) {
                return new Refusal(
                    RefusalCode::PaymentUnderWay,
                    'Another payment with this email address is going through now. Wait for it to finish, then sign in.',
                    'Another visitor\'s recurring purchase of the same email has a charge not yet settled.',
                );
            }

            return null;
        }

        return new Refusal(RefusalCode::ItemNotOffered, 'This is no longer offered, so nothing was charged. Start again from the Store.', 'The item is no longer sold by purchase to anyone, or the price is no longer offered.');
    }

    /**
     * None: an item asks no agreement.
     *
     * @param  PurchaseFacts  $purchase  The purchase.
     * @return list<AskedAgreement>
     */
    #[\Override]
    public function agreementsAsked(PurchaseFacts $purchase): array
    {
        return [];
    }

    /**
     * Take the lock of the address of a visitor's recurring purchase, so two of them with one address are
     * paid one at a time; nothing for a price paid once or a buyer on record, since an item bought so holds
     * no unit and two of its purchases take nothing else from each other.
     *
     * @param  PurchaseFacts  $purchase  The purchase.
     *
     * @throws \RuntimeException When another purchase holds the lock for longer than the wait.
     */
    #[\Override]
    public function lockForPlacing(PurchaseFacts $purchase): void
    {
        $digest = $purchase->purchase->email_digest;
        if ($digest === null || ! $this->visitorRecurs($purchase)) {
            return;
        }
        if (! $this->locks->takeForTransaction('itemPurchase.email.'.$digest, self::LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another recurring purchase of the same address took too long.');
        }
    }

    /**
     * Put a visitor on record, and make the recurring item for a recurring price, giving a visitor who buys at
     * one their first sign-in address and set-up link.
     *
     * @param  PurchaseFacts  $purchase  The purchase, with what was typed.
     *
     * @throws \LogicException When the purchase names no price, holds not one line, or a visitor's holds no
     *                         name; the purchases part then keeps the payment as a credit awaiting a decision.
     */
    #[\Override]
    public function place(PurchaseFacts $purchase): PlacedPurchase
    {
        $record = ItemPurchase::query()->where('purchase_id', $purchase->purchase->id)->first() ?? throw new \LogicException('A purchase of an item names its price.');
        $price = ItemPrice::query()->whereKey($record->item_price_id)->firstOrFail();
        $item = Item::query()->whereKey($price->item_id)->firstOrFail();
        if (count($purchase->lines) !== 1) {
            throw new \LogicException('A purchase of an item holds one line of its own.');
        }
        $line = $purchase->lines[0]->item;
        $buyer = $purchase->buyer ?? $this->newPerson($purchase);
        $days = $line->term;
        if ($days === null) {
            $this->log->info('A purchase of an item paid once was placed', ['purchaseId' => $purchase->purchase->public_id, 'itemId' => $item->public_id]);

            return new PlacedPurchase($buyer, [0 => $buyer], LedgerInvoiceType::Checkout, [new DueItem($line->type, $item->public_id, $line->words, $line->amount)], AgreementSigningPlace::Portal, []);
        }
        $countedFrom = $purchase->typed()['countedFrom'] ?? null;
        // A donation is given at the amount the purchase was priced at, whole, whatever its price says now.
        $amount = $record->amount ?? ($item->donation ? $line->amount->amount : null);
        $holding = $this->recurringItems->startForPurchase($buyer, $price, $amount, $days, is_string($countedFrom) ? $countedFrom : $days->startsOn);
        $this->log->info('A recurring item was made for a purchase', ['purchaseId' => $purchase->purchase->public_id, 'recurringItemId' => $holding->public_id]);
        if ($purchase->buyer === null) {
            $this->giveSignIn($purchase, $buyer);
        }

        return new PlacedPurchase($buyer, [0 => $buyer], LedgerInvoiceType::Checkout, [new DueItem($line->type, $holding->public_id, $line->words, $line->amount)], AgreementSigningPlace::Portal, [new PurchaseMadeItem(PurchaseMadeType::RecurringItem, $holding->public_id)]);
    }

    /**
     * Nothing more: the paid line records the recurring item's first span and sends what follows it.
     *
     * @param  PurchaseFacts  $purchase  The purchase, completed.
     */
    #[\Override]
    public function placed(PurchaseFacts $purchase): void {}

    /**
     * None: an item is bought at no event.
     *
     * @param  PurchaseFacts  $purchase  The purchase.
     */
    #[\Override]
    public function eventIdOf(PurchaseFacts $purchase): ?string
    {
        return null;
    }

    /**
     * What the statement says: the item's name as it was when the purchase was started.
     *
     * @param  PurchaseFacts  $purchase  The purchase.
     */
    #[\Override]
    public function description(PurchaseFacts $purchase): string
    {
        return mb_substr($purchase->purchase->subject_name, 0, self::DESCRIPTION_LENGTH);
    }

    /**
     * The refusal of a visitor's recurring price with an address on file, in joining's words (MEM-4).
     */
    public static function accountExists(): Refusal
    {
        return new Refusal(
            RefusalCode::AccountExists,
            'An account with this email address exists already. Sign in, with your password or a link sent to that address, and continue as yourself.',
            'The address is on file (D224): sign the person in, and they buy at a recurring price as themselves.',
        );
    }

    /**
     * Whether a purchase is a visitor's at a recurring price: a buyer not on record, and a price that recurs.
     *
     * @param  PurchaseFacts  $purchase  The purchase.
     */
    private function visitorRecurs(PurchaseFacts $purchase): bool
    {
        if ($purchase->buyer !== null || $purchase->purchase->buyer_person_id !== null) {
            return false;
        }
        $record = ItemPurchase::query()->where('purchase_id', $purchase->purchase->id)->first();
        $price = $record === null ? null : ItemPrice::query()->whereKey($record->item_price_id)->first();

        return $price !== null && $price->term->recurs() !== null;
    }

    /**
     * Whether another visitor's purchase of an item at a recurring price, open, of the same email, has a
     * charge not yet settled.
     *
     * @param  Purchase  $purchase  The purchase.
     */
    private function anotherUnderWay(Purchase $purchase): bool
    {
        if ($purchase->email_digest === null) {
            return false;
        }
        $others = Purchase::query()->where('type', PurchaseTypeValue::Item->value)->whereKeyNot($purchase->id)->whereNull('buyer_person_id')
            ->where('email_digest', $purchase->email_digest)->whereNull('completed_at')->whereNull('canceled_at')->whereNull('unfulfilled_reason')->get();
        foreach ($others as $other) {
            $record = ItemPurchase::query()->where('purchase_id', $other->id)->first();
            $price = $record === null ? null : ItemPrice::query()->whereKey($record->item_price_id)->first();
            if ($price !== null && $price->term->recurs() !== null && $this->purchases->chargeUnderWay($other)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Give a visitor just put on record for a recurring price the email they typed as their first sign-in
     * address, and push their set-up link; where another record signs in with that address, it is theirs
     * for messages alone and no link is sent. A purchase that holds no email gives nothing.
     *
     * @param  PurchaseFacts  $purchase  The purchase.
     * @param  Person  $person  The visitor, on record with no sign-in.
     */
    private function giveSignIn(PurchaseFacts $purchase, Person $person): void
    {
        $email = $purchase->details?->email;
        if ($email === null || trim($email) === '') {
            $this->log->info('A recurring buyer gave no email, so no sign-in is given', ['purchaseId' => $purchase->purchase->public_id]);

            return;
        }
        if ($this->signInAddresses->giveFirst($person, $email) === SignInAddressOutcome::Taken) {
            $this->log->info('A recurring buyer\'s address signs another record in, so it is theirs for messages alone and no set-up link is sent', ['purchaseId' => $purchase->purchase->public_id, 'personId' => $person->public_id]);

            return;
        }
        $this->setUpLinks->send($person);
    }

    /**
     * Put a visitor on record from the name and email typed, with no sign-in.
     *
     * @param  PurchaseFacts  $purchase  The purchase.
     *
     * @throws \LogicException When it holds no name.
     */
    private function newPerson(PurchaseFacts $purchase): Person
    {
        $name = $purchase->details?->name;
        if ($name === null || trim($name) === '') {
            throw new \LogicException('A visitor\'s purchase of an item holds the name typed.');
        }

        return $this->people->create(new NewPerson($name, null, $purchase->details->email));
    }
}
