<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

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
 * `POST /sessions/{sessionId}/purchases/{purchaseId}/address`: "Change it", beside the email address the held
 * step of the nonmember's side shows back (docs/design.md EVT-4, SEC-32, `cancelPurchase`). The server lets
 * the seats go, this browser forgets the purchase, and the session's page draws the form again with the
 * address put back, to be corrected. A refusal, a payment under way among them, is drawn on the side in
 * the server's words, and the purchase is kept. Where this browser holds no such purchase, or it is no
 * longer open, the page is drawn as it stands.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class ChangeSessionPurchaseAddress
{
    /**
     * @param  ApiClient  $api  The API, with no person's token for a visitor.
     * @param  HeldPurchases  $held  The purchase's secret and the address typed.
     * @param  FormOutcome  $outcome  Back to the session's page with a refusal.
     * @param  UrlGenerator  $urls  The session's page.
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
     * @param  string  $sessionId  The session's id, from the path.
     * @param  string  $purchaseId  The purchase's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId, string $purchaseId): RedirectResponse
    {
        $backTo = $this->urls->route('sessions.show', ['sessionId' => $sessionId]);
        $secret = $this->held->secretOf($sessionId, $purchaseId);
        $email = $this->held->find($sessionId)['email'] ?? null;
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
        $this->held->forget($sessionId);

        return $this->outcome->shown($request, $backTo, NonmemberSide::PART, $email === null ? [] : ['email' => $email]);
    }
}
