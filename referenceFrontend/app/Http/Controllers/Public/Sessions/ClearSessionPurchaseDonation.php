<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /sessions/{sessionId}/purchases/{purchaseId}/donation`: "No donation" on the held step of the
 * nonmember's side (docs/design.md PAY-18, `clearPurchaseDonation`), with the purchase's secret this
 * browser keeps. The server prices every line again without the donation, and the side draws the total it
 * answered. It acts in place ({@see NonmemberSide::PART}); a refusal is drawn under the line in the
 * server's words. A purchase this browser does not hold sends nothing.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class ClearSessionPurchaseDonation
{
    /**
     * @param  ApiClient  $api  The API, with no person's token for a visitor.
     * @param  HeldPurchases  $held  The purchase's secret.
     * @param  FormOutcome  $outcome  Back to the session's page.
     * @param  UrlGenerator  $urls  The session's page.
     */
    public function __construct(
        private ApiClient $api,
        private HeldPurchases $held,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Take the donation off.
     *
     * @param  Request  $request  The form.
     * @param  string  $sessionId  The session's id, from the path.
     * @param  string  $purchaseId  The purchase's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId, string $purchaseId): RedirectResponse
    {
        $backTo = $this->urls->route('sessions.show', ['sessionId' => $sessionId]);
        $secret = $this->held->secretOf($sessionId, $purchaseId);
        if ($secret === null) {
            return $this->outcome->shown($request, $backTo, NonmemberSide::PART);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'clearPurchaseDonation', NonmemberSide::DONATION_FORM, $backTo);
        }
        $cleared = $this->api->clearPurchaseDonation($purchaseId, $secret, $etag);
        if ($cleared instanceof Refusal) {
            return $this->outcome->refused($request, $cleared, 'clearPurchaseDonation', NonmemberSide::DONATION_FORM, $backTo);
        }

        return $this->outcome->shown($request, $backTo, NonmemberSide::PART);
    }
}
