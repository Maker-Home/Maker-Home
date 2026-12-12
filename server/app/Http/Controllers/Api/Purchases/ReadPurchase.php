<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Purchases;

use App\Http\Requests\Purchases\ReadPurchaseRequest;
use App\Http\Resources\Purchases\Purchase as PurchaseResource;
use App\Models\Purchases\Purchase;
use App\Services\Purchases\PurchaseCallers;
use App\Services\Purchases\Purchases;
use App\Support\Refusal;

/**
 * Read a purchase (docs/design.md PAY-2): where it stands, its price, the agreements it asks and what
 * completing it made. The page that pays a purchase reads it on opening and after each step, and until a
 * checkout of it is settled. While it is open, a discount code kept with it that no longer holds for its
 * buyer today is left out of its price, which is then what paying it would charge, and `discountCodeApplied`
 * is false.
 *
 * Anyone may read it with the purchase's secret, in the query: its id alone is answered as a purchase that
 * does not exist, and a wrong secret is counted against the caller's address. It carries no field of a
 * person.
 */
final readonly class ReadPurchase
{
    /**
     * @param  Purchases  $purchases  Reads it.
     * @param  PurchaseCallers  $callers  The reauthentication of its secret.
     */
    public function __construct(
        private Purchases $purchases,
        private PurchaseCallers $callers,
    ) {}

    /**
     * Read it.
     *
     * @param  ReadPurchaseRequest  $request  The secret.
     * @param  Purchase  $purchaseId  The purchase the path named.
     * @return PurchaseResource|Refusal A refusal with code `notFound` for a wrong secret.
     */
    public function __invoke(ReadPurchaseRequest $request, Purchase $purchaseId): PurchaseResource|Refusal
    {
        $proven = $this->callers->proven($request, $purchaseId, $request->secret());

        return $proven instanceof Refusal ? $proven : PurchaseResource::of($this->purchases->view($purchaseId));
    }
}
