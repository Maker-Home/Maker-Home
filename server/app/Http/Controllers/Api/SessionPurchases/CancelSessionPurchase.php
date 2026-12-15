<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionPurchases;

use App\Http\Resources\Purchases\Purchase as PurchaseResource;
use App\Models\Purchases\Purchase;
use App\Models\Sessions\Session;
use App\Services\Registrations\SessionHolds;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Let a hold of seats at a session go, as an admin (docs/design.md EVT-6, SEC-13): the purchase is
 * canceled, so its seats are free at once and what was typed is deleted. One not open is answered as it
 * stands. A purchase that is not one of this session's is answered not found, as an id that names nothing.
 */
final readonly class CancelSessionPurchase
{
    /**
     * @param  SessionHolds  $holds  The purchases of the session.
     */
    public function __construct(private SessionHolds $holds) {}

    /**
     * Let it go.
     *
     * @param  Session  $sessionId  The session the path named.
     * @param  Purchase  $purchaseId  The purchase the path named.
     * @return PurchaseResource|Refusal A refusal with code `notFound` for a purchase of no such session's, or
     *                                  `paymentUnderWay` while a charge for it is not settled.
     */
    public function __invoke(Session $sessionId, Purchase $purchaseId): PurchaseResource|Refusal
    {
        $purchase = $this->holds->find($sessionId, $purchaseId->public_id);
        if ($purchase === null) {
            return StandardRefusals::notFound();
        }
        $canceled = $this->holds->letGo($sessionId, $purchase);

        return $canceled instanceof Refusal ? $canceled : PurchaseResource::of($canceled);
    }
}
