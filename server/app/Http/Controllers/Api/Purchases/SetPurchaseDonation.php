<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Purchases;

use App\Http\Requests\Purchases\SetPurchaseDonationRequest;
use App\Http\Resources\Purchases\Purchase as PurchaseResource;
use App\Models\Purchases\Purchase;
use App\Services\Purchases\PurchaseCallers;
use App\Services\Purchases\PurchasePrices;
use App\Support\Refusal;

/**
 * Add a donation to a purchase (docs/design.md PAY-18, POR-20): the purchase's own page calls it when the
 * buyer types an amount under Add a donation, chooses what it goes toward, and presses Add, where a
 * membership or a seat is bought. It goes toward a donation item that anyone may give, named by its price
 * paid once, at that price's amount or, where the price has none, at the amount typed. The donation is one
 * more line, of the type `donation`, after the purchase's own, and gives once. No discount code takes anything
 * off it, and it is taxed as the tax table classes its type. Every line is priced again, and the answer shows
 * the new total. A discount code kept with the purchase that no longer holds is taken off, and the lines are
 * priced without it. A donation set again replaces the one added. It is recorded when the purchase is paid.
 *
 * Anyone may call it with the purchase's secret. A PUT, so sending it twice is the same as once.
 */
final readonly class SetPurchaseDonation
{
    /**
     * @param  PurchasePrices  $prices  Adds the donation and prices the purchase again.
     * @param  PurchaseCallers  $callers  The reauthentication of its secret.
     */
    public function __construct(
        private PurchasePrices $prices,
        private PurchaseCallers $callers,
    ) {}

    /**
     * Add it.
     *
     * @param  SetPurchaseDonationRequest  $request  The secret, the price and the amount.
     * @param  Purchase  $purchaseId  The purchase the path named.
     * @return PurchaseResource|Refusal A refusal with code `notFound` for a wrong secret; `purchaseExpired` for
     *                                  one no longer open; `paymentUnderWay` while a charge for it is not
     *                                  settled; `unavailable` where donations are not taken; `unknownReference`
     *                                  for a price that does not fit; `invalidArgument` for an amount left out or
     *                                  given against the price, or for a purchase of an item; `currencyRefused` for an amount in another
     *                                  currency; `priceUnavailable` where the price cannot be worked out.
     */
    public function __invoke(SetPurchaseDonationRequest $request, Purchase $purchaseId): PurchaseResource|Refusal
    {
        $proven = $this->callers->proven($request, $purchaseId, $request->secret());
        if ($proven instanceof Refusal) {
            return $proven;
        }
        $set = $this->prices->setDonation($purchaseId, $request->itemPriceId(), $request->amount());

        return $set instanceof Refusal ? $set : PurchaseResource::of($set);
    }
}
