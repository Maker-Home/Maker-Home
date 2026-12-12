<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\People\AddressOnFile;
use App\Contracts\RateLimits\FailureLimit;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Items\ItemTakenBy;
use App\Enums\Purchases\PurchaseSubjectType;
use App\Enums\Purchases\PurchaseType;
use App\Models\Items\Item;
use App\Models\Items\ItemPrice;
use App\Models\Items\ItemPurchase;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\PaymentMethods;
use App\Services\Purchases\Purchases;
use App\Support\Items\ItemLineWords;
use App\Support\Items\ItemPurchaseRefused;
use App\Support\Items\ItemPurchaseSettings;
use App\Support\Ledger\DueItem;
use App\Support\Purchases\NewPurchase;
use App\Support\Purchases\PurchaseSubject;
use App\Support\Purchases\StartedPurchase;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * Buying an item with a card entered (docs/design.md POR-20, PAY-18, PAY-24, SEC-13): a purchase of one price
 * of an item that anyone may take, paid at the checkout page where the card is entered, as a seat is. It
 * stays payable for a setting's seconds. Nothing of a person is made until it is paid
 * ({@see ItemPurchaseType}): a visitor gives a name and an email, kept as a purchase keeps what was typed,
 * and a buyer signed in gives neither. A recurring price saves the card entered, as joining saves it, and
 * makes a recurring item; a price paid once makes one paid line and holds nothing. A visitor who starts a
 * recurring price with an address on file is asked to sign in first, as joining asks (SVC-2, MEM-4): the
 * refusal `accountExists`, written as a refused credential against the caller's address. A price paid once
 * looks up no address. An item with numbered
 * units is not bought so, since its unit would have to be held while the card is entered.
 *
 * An earlier purchase is let go only by who started it: a caller not signed in who proves its secret, or a
 * buyer signed in, whose own open purchases of the item go (SEC-13). A refusal after one was let go undoes
 * letting it go.
 */
final readonly class ItemPurchases
{
    /**
     * @param  ConnectionResolverInterface  $connections  The start's own transaction. Its default connection is asked at each call.
     * @param  Purchases  $purchases  Opens the purchase, and lets an earlier one go.
     * @param  RecurringItems  $recurringItems  The days and the cost of a price's first part.
     * @param  PaymentMethods  $methods  Whether a buyer signed in has a saved method, which they keep.
     * @param  SettingsReader  $settings  How long it stays payable.
     * @param  MembershipDays  $days  The time now.
     * @param  AddressOnFile  $onFile  Whether the address a visitor typed for a recurring price is on file.
     * @param  FailureLimit  $failures  Records an address on file as a refused credential.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Purchases $purchases,
        private RecurringItems $recurringItems,
        private PaymentMethods $methods,
        private SettingsReader $settings,
        private MembershipDays $days,
        private AddressOnFile $onFile,
        private FailureLimit $failures,
        private LoggerInterface $log,
    ) {}

    /**
     * Whether an item is bought with a card entered: offered, taken by anyone, and with no numbered units.
     * Any other is answered as an item that does not exist, so nothing of an item for members is told.
     *
     * @param  Item  $item  The item.
     */
    public static function sold(Item $item): bool
    {
        return $item->offered && $item->taken_by === ItemTakenBy::Anyone && ! $item->numbered;
    }

    /**
     * Whether a purchase of an item at a price saves the card entered (R627): a recurring price saves it, as
     * joining does, unless the buyer has a saved method, which they keep. The one rule a purchase opened
     * here and a read of the item's prices share, so a price answers the checkout its purchase will ask.
     *
     * @param  ItemPrice  $price  The price.
     * @param  bool  $buyerHasSavedMethod  Whether the buyer has a saved method now; false for a visitor.
     */
    public function savesMethod(ItemPrice $price, bool $buyerHasSavedMethod): bool
    {
        return $price->term->recurs() !== null && ! $buyerHasSavedMethod;
    }

    /**
     * Start to buy an item at one of its prices, in a transaction of its own: first the earlier purchase the
     * caller proved the secret of, and for a buyer signed in their own open purchases of the item, are let
     * go; then the purchase is opened.
     *
     * @param  Item  $item  The item, which {@see sold()} answers true for.
     * @param  string  $itemPriceId  The public id of the price bought, as the caller sent it.
     * @param  ?int  $amount  The amount the giver chose, where the price has none; null otherwise.
     * @param  ?Person  $buyer  The buyer signed in; null for a visitor.
     * @param  ?string  $name  The name a visitor typed; null for a buyer signed in.
     * @param  ?string  $email  The email a visitor typed; null for a buyer signed in.
     * @param  string  $callerAddress  The caller's address.
     * @param  ?Purchase  $replacing  The earlier purchase of the item whose secret the caller proved; null for none.
     * @return StartedPurchase|Refusal A refusal with code `unknownReference` naming `itemPriceId` for a
     *                                 price that is not this item's or is not offered; `invalidArgument` naming `amount` for an amount
     *                                 left out where the price has none or given where it has one;
     *                                 `accountExists` for a visitor's recurring price with an address on file;
     *                                 `paymentUnderWay` while a charge for an earlier purchase let go is not
     *                                 settled; `overLimit` past the bounds on open purchases; and what the
     *                                 price quote answers, `currencyRefused` among it.
     *
     * @throws \LogicException For an item not sold so, or a buyer and a visitor's details both or neither.
     */
    public function start(Item $item, string $itemPriceId, ?int $amount, ?Person $buyer, ?string $name, ?string $email, string $callerAddress, ?Purchase $replacing): StartedPurchase|Refusal
    {
        if (! self::sold($item) || (($buyer === null) === ($name === null || $email === null))) {
            throw new \LogicException('An item anyone may take is bought by a buyer signed in or by a visitor\'s details, never both.');
        }
        $price = ItemPrice::query()->where('item_id', $item->id)->where('public_id', $itemPriceId)->where('offered', true)->first();
        if ($price === null) {
            return new Refusal(RefusalCode::UnknownReference, 'This item is not offered that way.', 'itemPriceId names no price of this item that is offered now.', ['itemPriceId' => 'Not a way this item is offered now.']);
        }
        if ($price->price_amount === null && $amount === null) {
            return new Refusal(RefusalCode::InvalidArgument, 'Give the amount you choose.', 'The price has no amount of its own, so amount is needed.', ['amount' => 'Needed for this price.']);
        }
        if ($price->price_amount !== null && $amount !== null) {
            return new Refusal(RefusalCode::InvalidArgument, 'This price has its own amount, so no other amount is given.', 'amount is given only for a price with no amount of its own.', ['amount' => 'Not for this price.']);
        }
        if ($buyer === null && $email !== null && $price->term->recurs() !== null && $this->onFile->listByEmail($email) !== []) {
            $this->failures->recordRefusedCredential($callerAddress);
            $this->log->info('A recurring purchase was refused: the address is on file', ['itemId' => $item->public_id]);

            return ItemPurchaseType::accountExists();
        }
        try {
            return $this->connections->connection()->transaction(fn (): StartedPurchase|Refusal => $this->opening($item, $price, $amount, $buyer, $name, $email, $callerAddress, $replacing));
        } catch (ItemPurchaseRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Opening, inside its own transaction. Where a refusal comes after an earlier purchase was let go, it
     * is thrown, so letting it go is undone with the rest.
     *
     * @param  Item  $item  The item.
     * @param  ItemPrice  $price  The price, offered.
     * @param  ?int  $amount  The amount the giver chose.
     * @param  ?Person  $buyer  The buyer signed in.
     * @param  ?string  $name  The name a visitor typed.
     * @param  ?string  $email  The email a visitor typed.
     * @param  string  $callerAddress  The caller's address.
     * @param  ?Purchase  $replacing  The earlier purchase proved.
     *
     * @throws ItemPurchaseRefused For a refusal after an earlier purchase was let go.
     */
    private function opening(Item $item, ItemPrice $price, ?int $amount, ?Person $buyer, ?string $name, ?string $email, string $callerAddress, ?Purchase $replacing): StartedPurchase|Refusal
    {
        $subject = new PurchaseSubject(PurchaseSubjectType::Item, $item->public_id, $item->name);
        $earlier = [...($replacing === null ? [] : [$replacing]), ...($buyer === null ? [] : $this->purchases->openOfBuyer($buyer, $subject))];
        foreach ($earlier as $purchase) {
            $underWay = $this->purchases->replace($purchase);
            if ($underWay !== null) {
                throw new ItemPurchaseRefused($underWay);
            }
        }
        [$days, $cost, $countedFrom] = $this->recurringItems->purchasePart($buyer, $price, $amount);
        $line = new DueItem(ItemLineWords::typeOf($item, $price->term), $item->public_id, ItemLineWords::of($item, $price->term, null), $cost, $days, ItemLineWords::taxClassKeyOf($item), classOfType: ItemLineWords::classOfTypeOf($item));
        $started = $this->purchases->open(new NewPurchase(
            PurchaseType::Item,
            $subject,
            1,
            $buyer,
            $buyer === null ? $name : null,
            $buyer === null ? $email : null,
            [$line],
            $this->savesMethod($price, $price->term->recurs() !== null && $buyer !== null && $this->methods->savedFor($buyer) !== null),
            $this->days->now()->modify('+'.$this->settings->integer(ItemPurchaseSettings::PURCHASE_SECONDS).' seconds'),
            ['countedFrom' => $countedFrom],
            $buyer,
            $callerAddress,
        ));
        if ($started instanceof Refusal) {
            if ($earlier !== []) {
                throw new ItemPurchaseRefused($started);
            }

            return $started;
        }
        (new ItemPurchase(['purchase_id' => $started->view->purchase->id, 'item_price_id' => $price->id, 'amount' => $amount]))->save();
        $this->log->info('A purchase of an item was started', ['purchaseId' => $started->view->purchase->public_id, 'itemId' => $item->public_id, 'term' => $price->term->value, 'onRecord' => $buyer !== null, 'replaced' => count($earlier)]);

        return $started;
    }
}
