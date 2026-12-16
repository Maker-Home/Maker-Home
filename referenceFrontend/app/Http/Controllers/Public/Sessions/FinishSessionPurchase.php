<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\CompletePurchaseRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Addresses\Addresses;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /sessions/{sessionId}/purchases/{purchaseId}/complete`: "Finish registering" on the held step of
 * the nonmember's side, where there is nothing to pay (docs/design.md EVT-4, `completePurchase`). The
 * server makes the person, each registration and the confirmation; the browser goes back to the session's
 * page, which says they are registered. A refusal, the hold run out among them, is drawn on the side in
 * the server's words. Where this browser holds no such purchase for the session, the page is drawn as it
 * stands.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class FinishSessionPurchase
{
    /**
     * @param  ApiClient  $api  The API, with no person's token for a visitor.
     * @param  HeldPurchases  $held  The purchase's secret.
     * @param  FormOutcome  $outcome  Back to the session's page.
     * @param  Addresses  $addresses  The pages of a program and of a session.
     */
    public function __construct(
        private ApiClient $api,
        private HeldPurchases $held,
        private FormOutcome $outcome,
        private Addresses $addresses,
    ) {}

    /**
     * Finish.
     *
     * @param  Request  $request  The form: its idempotency key.
     * @param  string  $sessionId  The session's id, from the path.
     * @param  string  $purchaseId  The purchase's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId, string $purchaseId): RedirectResponse
    {
        $backTo = $this->addresses->sessionById($sessionId);
        $secret = $this->held->secretOf($sessionId, $purchaseId);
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
