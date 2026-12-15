<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\SetPurchaseDonationRequest;
use App\ApiClient\SetPurchaseDonationRequestAmount;
use App\Services\Admin\FormOutcome;
use App\Services\Purchases\DonationLine;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /sessions/{sessionId}/purchases/{purchaseId}/donation`: a choice of the donation line on the held step
 * of the nonmember's side (docs/design.md PAY-18, `setPurchaseDonation`): a donation item's price with an
 * amount of its own, or "Other amount" with the amount typed, sent once with the purchase's secret this
 * browser keeps ({@see HeldPurchases::secretOf()}), never from the request. The server prices every line
 * again, and the side then draws the total it answered, its Pay button's amount with it. It acts in place
 * ({@see NonmemberSide::PART}). A refusal is drawn under the line in the server's words; an amount that
 * cannot be read is sent to nobody. A purchase this browser does not hold sends nothing.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class SetSessionPurchaseDonation
{
    /**
     * @param  ApiClient  $api  The API, with no person's token for a visitor.
     * @param  HeldPurchases  $held  The purchase's secret.
     * @param  DonationLine  $donations  What the press chose.
     * @param  FormOutcome  $outcome  Back to the session's page.
     * @param  UrlGenerator  $urls  The session's page.
     */
    public function __construct(
        private ApiClient $api,
        private HeldPurchases $held,
        private DonationLine $donations,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Add the donation.
     *
     * @param  Request  $request  The form: the price, and the amount typed for "Other amount".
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
        $chosen = $this->donations->chosen($request);
        if ($chosen instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $chosen, NonmemberSide::DONATION_FORM, $backTo);
        }
        $amount = $chosen['amount'] === null || $chosen['currency'] === null ? Omitted::Field : new SetPurchaseDonationRequestAmount($chosen['amount'], $chosen['currency']);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setPurchaseDonation', NonmemberSide::DONATION_FORM, $backTo);
        }
        $set = $this->api->setPurchaseDonation($purchaseId, new SetPurchaseDonationRequest($secret, $chosen['priceId'], $amount), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setPurchaseDonation', NonmemberSide::DONATION_FORM, $backTo);
        }

        return $this->outcome->shown($request, $backTo, NonmemberSide::PART);
    }
}
