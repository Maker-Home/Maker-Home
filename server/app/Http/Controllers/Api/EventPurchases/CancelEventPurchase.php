<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventPurchases;

use App\Http\Resources\Purchases\Purchase as PurchaseResource;
use App\Models\Events\Event;
use App\Models\Purchases\Purchase;
use App\Services\Registrations\EventHolds;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Let a hold of seats at an event go, as an admin (docs/design.md EVT-6, SEC-13): the purchase is
 * canceled, so its seats are free at once and what was typed is deleted. One not open is answered as it
 * stands. A purchase that is not one of this event's is answered not found, as an id that names nothing.
 */
final readonly class CancelEventPurchase
{
    /**
     * @param  EventHolds  $holds  The purchases of the event.
     */
    public function __construct(private EventHolds $holds) {}

    /**
     * Let it go.
     *
     * @param  Event  $eventId  The event the path named.
     * @param  Purchase  $purchaseId  The purchase the path named.
     * @return PurchaseResource|Refusal A refusal with code `notFound` for a purchase of no such event's, or
     *                                  `paymentUnderWay` while a charge for it is not settled.
     */
    public function __invoke(Event $eventId, Purchase $purchaseId): PurchaseResource|Refusal
    {
        $purchase = $this->holds->find($eventId, $purchaseId->public_id);
        if ($purchase === null) {
            return StandardRefusals::notFound();
        }
        $canceled = $this->holds->letGo($eventId, $purchase);

        return $canceled instanceof Refusal ? $canceled : PurchaseResource::of($canceled);
    }
}
