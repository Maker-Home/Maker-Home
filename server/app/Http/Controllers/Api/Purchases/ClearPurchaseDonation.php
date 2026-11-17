<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Purchases;

use App\Http\Requests\Purchases\ClearPurchaseDonationRequest;
use App\Http\Resources\Purchases\Purchase as PurchaseAnswer;
use App\Models\Purchases\Purchase;
use App\Services\Purchases\PurchaseCallers;
use App\Services\Purchases\PurchasePrices;
use App\Support\Refusal;

/**
 * Take the donation off a purchase (docs/design.md PAY-18): the purchase's own page calls it when the buyer
 * presses Remove beside an added donation. Every line is priced again without it. One with no donation is
 * answered as it stands.
 *
 * Anyone may call it with the purchase's secret. A DELETE, so sending it twice is the same as once.
 */
final readonly class ClearPurchaseDonation
{
    /**
     * @param  PurchasePrices  $prices  Takes the donation off and prices the purchase again.
     * @param  PurchaseCallers  $callers  The reauthentication of its secret.
     */
    public function __construct(
        private PurchasePrices $prices,
        private PurchaseCallers $callers,
    ) {}

    /**
     * Take it off.
     *
     * @param  ClearPurchaseDonationRequest  $request  The secret.
     * @param  Purchase  $purchaseId  The purchase the path named.
     * @return PurchaseAnswer|Refusal A refusal with code `notFound` for a wrong secret; `purchaseExpired` for
     *                                one no longer open; `paymentUnderWay` while a charge for it is not
     *                                settled; `codeRefused` where the code kept with it can no longer be
     *                                used; `currencyRefused` or `priceUnavailable` where the price cannot be
     *                                worked out.
     */
    public function __invoke(ClearPurchaseDonationRequest $request, Purchase $purchaseId): PurchaseAnswer|Refusal
    {
        $proven = $this->callers->proven($request, $purchaseId, $request->secret());
        if ($proven instanceof Refusal) {
            return $proven;
        }
        $cleared = $this->prices->clearDonation($purchaseId);

        return $cleared instanceof Refusal ? $cleared : PurchaseAnswer::of($cleared);
    }
}
