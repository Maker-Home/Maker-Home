<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CompletePurchaseRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /events/{eventId}/purchases/{purchaseId}/complete`: "Finish registering" on the held step of
 * the nonmember's side, where there is nothing to pay (docs/design.md EVT-4, `completePurchase`). The
 * server makes the person, each registration and the confirmation; the browser goes back to the event's
 * page, which says they are registered. A refusal, the hold run out among them, is drawn on the side in
 * the server's words. Where this browser holds no such purchase for the event, the page is drawn as it
 * stands.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class FinishEventPurchase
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
            return $this->outcome->shown($request, $backTo, NonmemberSide::PART);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'completePurchase', NonmemberSide::HELD_FORM, $backTo);
        }
        $completed = $this->api->completePurchase($purchaseId, new CompletePurchaseRequest($secret), $etag, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($completed instanceof Refusal) {
            return $this->outcome->refused($request, $completed, 'completePurchase', NonmemberSide::HELD_FORM, $backTo);
        }

        return $this->outcome->shown($request, $backTo, NonmemberSide::PART);
    }
}
