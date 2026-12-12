<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RespondsWith;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `DELETE /join/purchases/{purchaseId}/donation`: "No donation" under what a joining pays (docs/design.md
 * PAY-18, `clearPurchaseDonation`), with the purchase's secret from the joining this browser keeps. The
 * server prices every line again without the donation, and the join page draws the total it answered. It
 * acts in place ({@see ShowJoining::PRICE}); a refusal is drawn under the line in the server's words. A
 * purchase this session did not start is the page that says so.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
#[RespondsWith(PageReason::FlowStep)]
final readonly class ClearJoiningDonation
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  JoiningPurchase  $joining  The purchase this session keeps.
     * @param  FormOutcome  $outcome  Back to the purchase's page.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private ApiClient $api,
        private JoiningPurchase $joining,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Take the donation off.
     *
     * @param  Request  $request  The press.
     * @param  string  $purchaseId  The purchase's id.
     */
    public function __invoke(Request $request, string $purchaseId): RedirectResponse|Response
    {
        $kept = $this->joining->kept($purchaseId);
        if ($kept === null) {
            return $this->joining->notHere();
        }
        $page = JoinSteps::purchasePage($this->urls, $purchaseId);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'clearPurchaseDonation', ShowJoining::DONATION_FORM, $page);
        }
        $cleared = $this->api->clearPurchaseDonation($purchaseId, $kept->secret, $etag);
        if ($cleared instanceof Refusal) {
            return $this->outcome->refused($request, $cleared, 'clearPurchaseDonation', ShowJoining::DONATION_FORM, $page);
        }

        return new RedirectResponse($page, 303);
    }
}
