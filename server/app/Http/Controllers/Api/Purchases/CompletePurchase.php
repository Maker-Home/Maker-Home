<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Purchases;

use App\Http\Requests\Purchases\CompletePurchaseRequest;
use App\Http\Resources\Purchases\Purchase as PurchaseAnswer;
use App\Models\Purchases\Purchase;
use App\Services\Purchases\PurchaseCallers;
use App\Services\Purchases\PurchasePlacing;
use App\Support\Refusal;

/**
 * Complete a purchase that has nothing to pay (docs/design.md PAY-2): the page that pays a purchase calls
 * it in place of a checkout where the price is nothing, as for a free event. What it bought is made at
 * once, as a paid purchase's is when its charge succeeds, and the use of the discount code kept with it is
 * claimed in the same transaction (PAY-17). A purchase with something to pay is completed by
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
     * @return PurchaseAnswer|Refusal A refusal with code `notFound` for a wrong secret; `paymentNeeded` where
     *                                it has something to pay; `purchaseExpired` for one no longer open;
     *                                `paymentUnderWay` while a charge for it is not settled;
     *                                `agreementNeeded` naming each agreement still to sign; `codeRefused`
     *                                where the discount code kept with it can no longer be used;
     *                                `unavailable` where what it buys cannot be given now; and what its type
     *                                refuses now.
     */
    public function __invoke(CompletePurchaseRequest $request, Purchase $purchaseId): PurchaseAnswer|Refusal
    {
        $proven = $this->callers->proven($request, $purchaseId, $request->secret());
        if ($proven instanceof Refusal) {
            return $proven;
        }
        $completed = $this->placing->completeFree($purchaseId);

        return $completed instanceof Refusal ? $completed : PurchaseAnswer::of($completed);
    }
}
