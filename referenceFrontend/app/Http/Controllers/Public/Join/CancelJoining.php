<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\ApiClient;
use App\ApiClient\CancelPurchaseRequest;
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
 * `POST /join/purchases/{purchaseId}/cancellation`: "Choose another plan" on the page of a joining still
 * open (docs/design.md MEM-4, `cancelPurchase`). The server lets the purchase go, so it no longer counts
 * against the joinings one email may have open, and the browser goes to the plans. A refusal, a payment
 * under way among them, is drawn on the purchase's page in the server's words. A purchase this session did
 * not start is the page that says so.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
#[RespondsWith(PageReason::FlowStep)]
final readonly class CancelJoining
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  JoiningPurchase  $joining  The purchase this session keeps.
     * @param  FormOutcome  $outcome  Back to the purchase's page with a refusal.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private ApiClient $api,
        private JoiningPurchase $joining,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Let the joining go.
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
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'cancelPurchase', ShowJoining::FORM, JoinSteps::purchasePage($this->urls, $purchaseId));
        }
        $canceled = $this->api->cancelPurchase($purchaseId, new CancelPurchaseRequest($kept->secret), $etag);
        if ($canceled instanceof Refusal) {
            return $this->outcome->refused($request, $canceled, 'cancelPurchase', ShowJoining::FORM, JoinSteps::purchasePage($this->urls, $purchaseId));
        }

        return new RedirectResponse($this->urls->route('join', [], false), 303);
    }
}
