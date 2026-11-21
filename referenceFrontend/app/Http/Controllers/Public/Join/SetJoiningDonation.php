<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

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
use Illuminate\Http\Response;

/**
 * `PUT /join/purchases/{purchaseId}/donation`: a choice of the donation line under what a joining pays
 * (docs/design.md PAY-18, `setPurchaseDonation`): a donation item's price with an amount of its own, or
 * "Other amount" with the amount typed, sent once with the purchase's secret from the joining this browser
 * keeps, never from the request. The server prices every line again, and the join page then draws its
 * lines and the total it answered. It acts in place, redrawing what is paid and the button that pays
 * ({@see ShowJoining::PRICE}). A refusal is drawn under the line in the server's words; an amount that
 * cannot be read is sent to nobody. A purchase this session did not start is the page that says so.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class SetJoiningDonation
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  JoiningPurchase  $joining  The purchase this session keeps.
     * @param  DonationLine  $donations  What the press chose.
     * @param  FormOutcome  $outcome  Back to the purchase's page.
     * @param  AdminFeedback  $feedback  Where a choice that cannot be read is kept for the page.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private ApiClient $api,
        private JoiningPurchase $joining,
        private DonationLine $donations,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * Add the donation.
     *
     * @param  Request  $request  The press: the price, and the amount typed for "Other amount".
     * @param  string  $purchaseId  The purchase's id.
     */
    public function __invoke(Request $request, string $purchaseId): RedirectResponse|Response
    {
        $kept = $this->joining->kept($purchaseId);
        if ($kept === null) {
            return $this->joining->notHere();
        }
        $page = JoinSteps::purchasePage($this->urls, $purchaseId);
        $chosen = $this->donations->chosen($request);
        if ($chosen instanceof ShownRefusal) {
            $this->feedback->refused($chosen, ShowJoining::DONATION_FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($page, 303);
        }
        $amount = $chosen['amount'] === null || $chosen['currency'] === null ? Omitted::Field : new SetPurchaseDonationRequestAmount($chosen['amount'], $chosen['currency']);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setPurchaseDonation', ShowJoining::DONATION_FORM, $page);
        }
        $set = $this->api->setPurchaseDonation($purchaseId, new SetPurchaseDonationRequest($kept->secret, $chosen['priceId'], $amount), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setPurchaseDonation', ShowJoining::DONATION_FORM, $page);
        }

        return new RedirectResponse($page, 303);
    }
}
