<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\SetPurchaseDonationRequest;
use App\ApiClient\SetPurchaseDonationRequestAmount;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Purchases\DonationLine;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /events/{eventId}/purchases/{purchaseId}/donation`: a choice of the donation line on the held step
 * of the nonmember's side (docs/design.md PAY-18, `setPurchaseDonation`): a donation item's price with an
 * amount of its own, or "Other amount" with the amount typed, sent once with the purchase's secret this
 * browser keeps ({@see HeldPurchases::secretOf()}), never from the request. The server prices every line
 * again, and the side then draws the total it answered, its Pay button's amount with it. It acts in place
 * ({@see NonmemberSide::PART}). A refusal is drawn under the line in the server's words; an amount that
 * cannot be read is sent to nobody. A purchase this browser does not hold sends nothing.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class SetEventPurchaseDonation
{
    /**
     * @param  ApiClient  $api  The API, with no person's token for a visitor.
     * @param  HeldPurchases  $held  The purchase's secret.
     * @param  DonationLine  $donations  What the press chose.
     * @param  FormOutcome  $outcome  Back to the event's page.
     * @param  AdminFeedback  $feedback  Where a choice that cannot be read is kept for the page.
     * @param  UrlGenerator  $urls  The event's page.
     */
    public function __construct(
        private ApiClient $api,
        private HeldPurchases $held,
        private DonationLine $donations,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * Add the donation.
     *
     * @param  Request  $request  The form: the price, and the amount typed for "Other amount".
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
        $chosen = $this->donations->chosen($request);
        if ($chosen instanceof ShownRefusal) {
            $this->feedback->refused($chosen, NonmemberSide::DONATION_FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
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

        return new RedirectResponse($backTo, 303);
    }
}
