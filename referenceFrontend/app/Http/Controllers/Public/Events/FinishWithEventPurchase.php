<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Purchase;
use App\ApiClient\PurchaseState;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /events/{eventId}/purchases/{purchaseId}/done`: "Register someone else" once a visitor is
 * registered, and "Done" where it was paid and could not be given, on the nonmember's side of an event's
 * panel (docs/design.md EVT-4, SEC-19). This browser forgets the purchase and its checkouts at once, so the
 * next person at a shared computer sees the form and nothing of the last, and the event's page draws the
 * form. A purchase still open is not forgotten by it. Where this browser holds no such purchase, the page
 * is drawn as it stands.
 */
final readonly class FinishWithEventPurchase
{
    /**
     * @param  ApiClient  $api  The API, with no person's token for a visitor.
     * @param  HeldPurchases  $held  The purchase kept.
     * @param  FormOutcome  $outcome  Back to the page.
     * @param  UrlGenerator  $urls  The event's page.
     */
    public function __construct(
        private ApiClient $api,
        private HeldPurchases $held,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Forget the purchase.
     *
     * @param  Request  $request  The press.
     * @param  string  $eventId  The event's id, from the path.
     * @param  string  $purchaseId  The purchase's id, from the path.
     */
    public function __invoke(Request $request, string $eventId, string $purchaseId): RedirectResponse
    {
        $backTo = $this->urls->route('events.event', ['eventId' => $eventId]);
        $secret = $this->held->secretOf($eventId, $purchaseId);
        if ($secret === null) {
            return $this->outcome->shown($request, $backTo, NonmemberSide::PART);
        }
        $purchase = $this->api->readPurchase($purchaseId, $secret);
        if (! $purchase instanceof Purchase || in_array($purchase->state, [PurchaseState::Completed, PurchaseState::Unfulfilled], true)) {
            $this->held->forget($eventId);
        }

        return $this->outcome->shown($request, $backTo, NonmemberSide::PART);
    }
}
