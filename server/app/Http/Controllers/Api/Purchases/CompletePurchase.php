<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Purchases;

use App\Http\Requests\Purchases\CompletePurchaseRequest;
use App\Http\Resources\Purchases\Purchase as PurchaseResource;
use App\Models\Purchases\Purchase;
use App\Services\Purchases\PurchaseCallers;
use App\Services\Purchases\PurchasePlacing;
use App\Support\Refusal;

/**
 * Complete a purchase that has nothing to pay (docs/design.md PAY-2): the page that pays a purchase calls
 * it in place of a checkout where nothing is due, as for a free session, or where the buyer's credit covers its
 * total (PAY-32): that credit is then kept as its hold and spent on its invoice, with no checkout, charge or
 * receipt, and its `amountDue` is nothing. What it bought is made at
 * once, as a paid purchase's is when its charge succeeds, and the use of the discount code kept with it is
 * claimed in the same transaction (PAY-17). A discount code kept with it that no longer holds is taken off
 * first, so a purchase it made free is then one with something to pay, `paymentNeeded`, as is one whose
 * code's last use another order claimed at that moment. A purchase with something to pay is completed by
 * paying it, and one completed already is answered as it stands. Where what it buys cannot be given now,
 * nothing of it is made, no person among it, and it stays open.
 *
 * Anyone may call it with the purchase's secret. It takes no payment, so it does not ask the checkout guard,
 * and a pause of public checkout does not close it. It keeps an idempotency key.
 */
final readonly class CompletePurchase
{
    /**
     * @param  PurchasePlacing  $placing  Completes it.
     * @param  PurchaseCallers  $callers  The reauthentication of its secret.
     */
    public function __construct(
        private PurchasePlacing $placing,
        private PurchaseCallers $callers,
    ) {}

    /**
     * Complete it.
     *
     * @param  CompletePurchaseRequest  $request  The secret.
     * @param  Purchase  $purchaseId  The purchase the path named.
     * @return PurchaseResource|Refusal A refusal with code `notFound` for a wrong secret, or a buyer merged
     *                                  into another person; `paymentNeeded` where something is due once the
     *                                  buyer's credit comes off; `purchaseExpired` for one no longer open;
     *                                  `paymentUnderWay` while a charge for it is not settled;
     *                                  `agreementNeeded` naming each agreement still to sign;
     *                                  `priceUnavailable` or `currencyRefused` where it cannot be priced
     *                                  without a code that no longer holds; `unavailable` where what it buys cannot be given now; and what its type
     *                                  refuses now.
     */
    public function __invoke(CompletePurchaseRequest $request, Purchase $purchaseId): PurchaseResource|Refusal
    {
        $proven = $this->callers->proven($request, $purchaseId, $request->secret());
        if ($proven instanceof Refusal) {
            return $proven;
        }
        $completed = $this->placing->completeFree($purchaseId);

        return $completed instanceof Refusal ? $completed : PurchaseResource::of($completed);
    }
}
