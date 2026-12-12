<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Purchases;

use App\Http\Requests\Purchases\CancelPurchaseRequest;
use App\Http\Resources\Purchases\Purchase as PurchaseResource;
use App\Models\Purchases\Purchase;
use App\Services\Purchases\PurchaseCallers;
use App\Services\Purchases\Purchases;
use App\Support\Refusal;

/**
 * Cancel a purchase not yet paid (docs/design.md PAY-2): the page that pays a purchase calls it when the
 * person turns back, so a seat it holds is let go at once. What was typed is deleted. One completed is
 * answered as it stands: what it made is canceled by that record's own operation. One no longer open is
 * answered as it stands too.
 *
 * Anyone may call it with the purchase's secret.
 */
final readonly class CancelPurchase
{
    /**
     * @param  Purchases  $purchases  Cancels it.
     * @param  PurchaseCallers  $callers  The reauthentication of its secret.
     */
    public function __construct(
        private Purchases $purchases,
        private PurchaseCallers $callers,
    ) {}

    /**
     * Cancel it.
     *
     * @param  CancelPurchaseRequest  $request  The secret.
     * @param  Purchase  $purchaseId  The purchase the path named.
     * @return PurchaseResource|Refusal A refusal with code `notFound` for a wrong secret; `paymentUnderWay`
     *                                  while a charge for it is not settled.
     */
    public function __invoke(CancelPurchaseRequest $request, Purchase $purchaseId): PurchaseResource|Refusal
    {
        $proven = $this->callers->proven($request, $purchaseId, $request->secret());
        if ($proven instanceof Refusal) {
            return $proven;
        }
        $canceled = $this->purchases->cancel($purchaseId);

        return $canceled instanceof Refusal ? $canceled : PurchaseResource::of($canceled);
    }
}
