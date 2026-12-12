<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Purchases;

use App\Contracts\People\PersonRepository;
use App\Contracts\RateLimits\FailureLimit;
use App\Contracts\RateLimits\TargetLimit;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Purchases\PurchaseSubjectType;
use App\Enums\Purchases\PurchaseType;
use App\Http\Requests\Purchases\StartItemPurchaseRequest;
use App\Http\Resources\Purchases\PurchaseStarted;
use App\Models\Items\Item;
use App\Models\Purchases\Purchase;
use App\Services\Items\ItemPurchases;
use App\Services\Items\ItemResources;
use App\Services\Permissions\RecordPermissions;
use App\Services\Purchases\PurchaseCallers;
use App\Services\Purchases\Purchases;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Purchases\PurchaseReplacement;
use App\Support\RateLimits\RateLimitTarget;
use App\Support\Refusal;

/**
 * Start to buy an item with a card entered (docs/design.md POR-20, PAY-18, PAY-24): the Store and the donate
 * page call it for an item that anyone may take, for a visitor, or for a person signed in who has no saved
 * method or would rather enter a card. It answers a purchase of one price of the item and its secret, given
 * this once; the page then pays it with `startPurchaseCheckout`, where the card is entered at the payment
 * plugin's checkout page and no card data reaches this server. Nothing of a person is made until the
 * payment succeeds. A recurring price saves the card entered, as joining saves it, and makes a recurring
 * item when paid; a price paid once makes one paid line and holds nothing. A donation's receipt follows its
 * payment. A visitor who buys at a recurring price is sent the link to set up their sign-in once it is
 * paid, so they stop it signed in (SVC-2).
 *
 * A caller nobody signed in types a name and an email; a caller signed in types neither and buys as
 * themselves. The item is judged first, as its read judges it: a caller who may not manage items is refused
 * an item that is not offered naming `members.item.edit`. An item
 * offered that not everyone may take, or that hands out numbered units, and to a caller who manages items
 * one not offered, is answered as an item that does not exist, so nothing of an item for members is told
 * to a visitor. A price
 * that is not the item's, or is not offered, is refused `unknownReference`. For a price paid once, the answer and its
 * time are the same whatever is on file: no address typed is looked up. A visitor's recurring price with an
 * address on file is refused `accountExists` and written as a refused credential, as joining refuses one
 * (MEM-4, its exception to SEC-16). The email typed is counted under the one count every message to a typed
 * address shares.
 *
 * Opening a purchase cancels no other by itself, so a stranger who types an address stops no purchase of
 * its owner (SEC-13). A caller not signed in who goes back sends `replacementFor`, the id and the secret of
 * the purchase of the same item they started before, and that one is canceled first; a buyer signed in has
 * their own open purchases of the item canceled. Either stays open where the new one is refused, and one
 * whose charge is not settled refuses `paymentUnderWay`. A wrong secret is answered as a purchase that does
 * not exist, written as a refused credential against the caller's address, and counted once, as a failure
 * of the class by the rate limit step.
 */
final readonly class StartItemPurchase
{
    /**
     * @param  ItemPurchases  $purchases  Opens it.
     * @param  PersonRepository  $people  The person signed in.
     * @param  TargetLimit  $targets  Counts the email typed.
     * @param  AddressFingerprints  $fingerprints  The one form a typed address is counted by.
     * @param  PurchaseCallers  $callers  The earlier purchase's secret, and the caller's address.
     * @param  Purchases  $records  The earlier purchase named.
     * @param  FailureLimit  $failures  Records an earlier purchase named that does not exist.
     * @param  ItemResources  $items  Whether the caller manages items, as the item's read asks it.
     */
    public function __construct(
        private ItemPurchases $purchases,
        private PersonRepository $people,
        private TargetLimit $targets,
        private AddressFingerprints $fingerprints,
        private PurchaseCallers $callers,
        private Purchases $records,
        private FailureLimit $failures,
        private ItemResources $items,
    ) {}

    /**
     * Start it.
     *
     * @param  StartItemPurchaseRequest  $request  The price, the amount, and who buys.
     * @param  Item  $itemId  The item the path names.
     * @return PurchaseStarted|Refusal A refusal with code `permissionMissing` naming `members.item.edit` for an
     *                                 item not offered, to a caller who may not manage items; `notFound` for
     *                                 any other item not bought so, or for an
     *                                 earlier purchase named with a secret not its own; `unknownReference`
     *                                 naming `itemPriceId` for a price not the item's or not offered; `invalidArgument` for
     *                                 what a caller signed in types, what a caller nobody signed in leaves
     *                                 out, an amount left out or given against the price, or an earlier
     *                                 purchase of another item; `paymentUnderWay` while an earlier
     *                                 purchase's charge is not settled; `overLimit` past the count of the
     *                                 email typed or the open purchases; `accountExists` for a visitor's
     *                                 recurring price with an address on file; and
     *                                 `priceUnavailable` and `currencyRefused` as the price quote answers.
     */
    public function __invoke(StartItemPurchaseRequest $request, Item $itemId): PurchaseStarted|Refusal
    {
        if (! $itemId->offered && ! $this->items->wholeFor(Caller::of($request))) {
            return RecordPermissions::notPermitted($request, Permission::MembersItemEdit);
        }
        if (! ItemPurchases::sold($itemId)) {
            return StandardRefusals::notFound();
        }
        $signedIn = Caller::of($request)->signedInPersonId();
        $buyer = $signedIn === null ? null : $this->people->find($signedIn->value);
        $email = null;
        $name = null;
        $earlier = null;
        if ($buyer !== null) {
            $sent = $request->typedFields();
            if ($sent !== []) {
                return StandardRefusals::invalidArgument(array_fill_keys($sent, 'This is on record already, so it is not sent when signed in.'), 'A signed-in caller buys as themselves and types neither who they are nor an earlier purchase.');
            }
        } else {
            $missing = $request->missingFields();
            if ($missing !== []) {
                return StandardRefusals::invalidArgument($missing, 'A caller nobody signed in sends name and email.');
            }
            $name = $request->name();
            $email = $request->email();
            $replacing = $request->replacementFor();
            $earlier = $replacing === null ? null : $this->earlier($request, $replacing, $itemId);
            if ($earlier instanceof Refusal) {
                return $earlier;
            }
            $over = $email === null ? null : $this->targets->countTarget(RateLimitClass::PublicWriting, RateLimitTarget::typedAddress($email, $this->fingerprints));
            if ($over !== null) {
                return $over->refusal;
            }
        }
        $started = $this->purchases->start($itemId, $request->itemPriceId(), $request->amount(), $buyer, $name, $email, $this->callers->addressOf($request), $earlier);

        return $started instanceof Refusal ? $started : PurchaseStarted::of($started);
    }

    /**
     * The earlier purchase the caller named, once its secret is proven and it is shown to be of this item.
     *
     * @param  StartItemPurchaseRequest  $request  The call.
     * @param  PurchaseReplacement  $replacing  What was sent.
     * @param  Item  $item  The item bought now.
     * @return Purchase|Refusal A refusal with code `notFound` for a purchase that does not exist or a secret
     *                          not its own, each recorded; `invalidArgument` for a purchase of anything but
     *                          this item.
     */
    private function earlier(StartItemPurchaseRequest $request, PurchaseReplacement $replacing, Item $item): Purchase|Refusal
    {
        $purchase = $this->records->find($replacing->purchaseId);
        if ($purchase === null) {
            $this->failures->recordRefusedCredential($this->callers->addressOf($request));

            return StandardRefusals::notFound();
        }
        $proven = $this->callers->proven($request, $purchase, $replacing->secret);
        if ($proven instanceof Refusal) {
            return $proven;
        }
        if ($purchase->type !== PurchaseType::Item || $purchase->subject_type !== PurchaseSubjectType::Item || $purchase->subject_reference !== $item->public_id) {
            return StandardRefusals::invalidArgument(['replacementFor.purchaseId' => 'That purchase is not of this item, so it is not replaced.'], 'The purchase replaced is not a purchase of the item the path names.');
        }

        return $purchase;
    }
}
