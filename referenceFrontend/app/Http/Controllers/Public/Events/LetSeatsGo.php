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
 * `POST /events/{eventId}/purchases/{purchaseId}/cancel`: "Let my seat go" on the held step of the
 * nonmember's side (docs/design.md EVT-6, `cancelPurchase`). The server cancels the purchase, so its
 * seats are free for someone else at once; this browser forgets it, and the event's page draws the form
 * again and says the seat was let go. A refusal, a payment under way among them, is drawn on the side in
 * the server's words, and the purchase is kept. Where it was completed meanwhile, the page says they are
 * registered.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class LetSeatsGo
{
    /**
     * @param  ApiClient  $api  The API, with no person's token for a visitor.
     * @param  HeldPurchases  $held  The purchase's secret.
     * @param  FormOutcome  $outcome  Back to the event's page.
     * @param  UrlGenerator  $urls  The event's page.
     */
    public function __construct(
        private ApiClient $api,
        private HeldPurchases $held,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Let the seats go.
     *
     * @param  Request  $request  The form.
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
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'cancelPurchase', NonmemberSide::HELD_FORM, $backTo);
        }
        $canceled = $this->api->cancelPurchase($purchaseId, new CancelPurchaseRequest($secret), $etag);
        if ($canceled instanceof Refusal) {
            return $this->outcome->refused($request, $canceled, 'cancelPurchase', NonmemberSide::HELD_FORM, $backTo);
        }
        if ($canceled->state !== PurchaseState::Canceled) {
            return $this->outcome->shown($request, $backTo, NonmemberSide::PART);
        }
        $this->held->forget($eventId);

        return $this->outcome->shown($request, $backTo, NonmemberSide::PART);
    }
}
