<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CancelPurchaseRequest;
use App\ApiClient\PurchaseState;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /events/{eventId}/purchases/{purchaseId}/address`: "Change it", beside the email address the held
 * step of the nonmember's side shows back (docs/design.md EVT-4, SEC-32, `cancelPurchase`). The server lets
 * the seats go, this browser forgets the purchase, and the event's page draws the form again with the
 * address put back, to be corrected. A refusal, a payment under way among them, is drawn on the side in
 * the server's words, and the purchase is kept. Where this browser holds no such purchase, or it is no
 * longer open, the page is drawn as it stands.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class ChangeEventPurchaseAddress
{
    /**
     * @param  ApiClient  $api  The API, with no person's token for a visitor.
     * @param  HeldPurchases  $held  The purchase's secret and the address typed.
     * @param  FormOutcome  $outcome  Back to the event's page with a refusal.
     * @param  UrlGenerator  $urls  The event's page.
     */
    public function __construct(
        private ApiClient $api,
        private HeldPurchases $held,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Let the seats go, and draw the form with the address.
     *
     * @param  Request  $request  The press.
     * @param  string  $eventId  The event's id, from the path.
     * @param  string  $purchaseId  The purchase's id, from the path.
     */
    public function __invoke(Request $request, string $eventId, string $purchaseId): RedirectResponse
    {
        $backTo = $this->urls->route('events.event', ['eventId' => $eventId]);
        $secret = $this->held->secretOf($eventId, $purchaseId);
        $email = $this->held->find($eventId)['email'] ?? null;
        if ($secret === null) {
            return new RedirectResponse($backTo, 303);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'cancelPurchase', NonmemberSide::HELD_FORM, $backTo);
        }
        $canceled = $this->api->cancelPurchase($purchaseId, new CancelPurchaseRequest($secret), $etag);
        if ($canceled instanceof Refusal) {
            return $this->outcome->refused($request, $canceled, 'cancelPurchase', NonmemberSide::HELD_FORM, $backTo);
        }
        if ($canceled->state !== PurchaseState::Canceled) {
            return new RedirectResponse($backTo, 303);
        }
        $this->held->forget($eventId);
        if ($email !== null) {
            $request->merge(['email' => $email]);
            $request->flashOnly(['email']);
        }

        return new RedirectResponse($backTo, 303);
    }
}
