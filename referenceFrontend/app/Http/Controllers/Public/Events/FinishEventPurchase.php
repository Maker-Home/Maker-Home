<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CompletePurchaseRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /events/{eventId}/purchases/{purchaseId}/completion`: "Finish registering" on the held step of
 * the nonmember's side, where there is nothing to pay (docs/design.md EVT-4, `completePurchase`). The
 * server makes the person, each registration and the confirmation; the browser goes back to the event's
 * page, which says they are registered. A refusal, the hold run out among them, is drawn on the side in
 * the server's words. Where this browser holds no such purchase for the event, the page is drawn as it
 * stands.
 */
final readonly class FinishEventPurchase
{
    /**
     * @param  ApiClient  $api  The API, with no person's token for a visitor.
     * @param  HeldPurchases  $held  The purchase's secret.
     * @param  FormOutcome  $outcome  Back to the event's page.
     * @param  UrlGenerator  $urls  The event's page.
     * @param  HeldAddressCheck  $address  The tick that the address shown is right.
     */
    public function __construct(
        private ApiClient $api,
        private HeldPurchases $held,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private HeldAddressCheck $address,
    ) {}

    /**
     * Finish.
     *
     * @param  Request  $request  The form: its idempotency key.
     * @param  string  $eventId  The event's id, from the path.
     * @param  string  $purchaseId  The purchase's id, from the path.
     */
    public function __invoke(Request $request, string $eventId, string $purchaseId): RedirectResponse
    {
        $backTo = $this->urls->route('events.event', ['eventId' => $eventId]);
        $secret = $this->held->secretOf($eventId, $purchaseId);
        if ($secret === null) {
            return new RedirectResponse($backTo, 303);
        }
        if (! $this->address->passes($request, $eventId)) {
            return new RedirectResponse($backTo, 303);
        }
        $completed = $this->api->completePurchase($purchaseId, new CompletePurchaseRequest($secret), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($completed instanceof Refusal) {
            return $this->outcome->refused($request, $completed, 'completePurchase', NonmemberSide::HELD_FORM, $backTo);
        }

        return new RedirectResponse($backTo, 303);
    }
}
