<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Purchases;

use App\Http\Requests\Purchases\ClearPurchaseDiscountCodeRequest;
use App\Http\Resources\Purchases\Purchase as PurchaseResource;
use App\Models\Purchases\Purchase;
use App\Services\Purchases\PurchaseCallers;
use App\Services\Purchases\PurchasePrices;
use App\Support\Refusal;

/**
 * Take the discount code off a purchase (docs/design.md PAY-17, R622): the purchase's own page calls it when
 * the buyer presses Remove under an applied code. Every line is priced again without it. One with no code is
 * answered as it stands. A use the purchase claimed at an earlier charge that failed is released when its
 * next charge is ordered, or freed when it expires.
 *
 * Anyone may call it with the purchase's secret. A DELETE, so sending it twice is the same as once.
 */
final readonly class ClearPurchaseDiscountCode
{
    /**
     * @param  PurchasePrices  $prices  Takes the code off and prices the purchase again.
     * @param  PurchaseCallers  $callers  The reauthentication of its secret.
     */
    public function __construct(
        private PurchasePrices $prices,
        private PurchaseCallers $callers,
    ) {}

    /**
     * Take it off.
     *
     * @param  ClearPurchaseDiscountCodeRequest  $request  The secret.
     * @param  Purchase  $purchaseId  The purchase the path named.
     * @return PurchaseResource|Refusal A refusal with code `notFound` for a wrong secret; `purchaseExpired` for
     *                                  one no longer open; `paymentUnderWay` while a charge for it is not
     *                                  settled; `currencyRefused` or `priceUnavailable` where the price cannot
     *                                  be worked out.
     */
    public function __invoke(ClearPurchaseDiscountCodeRequest $request, Purchase $purchaseId): PurchaseResource|Refusal
    {
        $proven = $this->callers->proven($request, $purchaseId, $request->secret());
        if ($proven instanceof Refusal) {
            return $proven;
        }
        $cleared = $this->prices->clearCode($purchaseId);

        return $cleared instanceof Refusal ? $cleared : PurchaseResource::of($cleared);
    }
}
