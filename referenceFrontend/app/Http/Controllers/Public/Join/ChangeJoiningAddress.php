<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\ApiClient;
use App\ApiClient\CancelPurchaseRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Purchases\PurchaseSessions;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /join/purchases/{purchaseId}/address`: "Change it", beside the email address a visitor's joining
 * shows back (docs/design.md MEM-4, `cancelPurchase`). The server lets the purchase go, this browser
 * forgets it, and the plan's form is drawn again with the address put back, to be corrected. A refusal, a
 * payment under way among them, is drawn on the purchase's page in the server's words. A purchase this
 * session did not start is the page that says so.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class ChangeJoiningAddress
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  JoiningPurchase  $joining  The purchase this session keeps.
     * @param  PurchaseSessions  $purchases  Forgets it.
     * @param  FormOutcome  $outcome  Back to the purchase's page with a refusal.
     * @param  Session  $session  The address put back, for the plan's page.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private ApiClient $api,
        private JoiningPurchase $joining,
        private PurchaseSessions $purchases,
        private FormOutcome $outcome,
        private Session $session,
        private UrlGenerator $urls,
    ) {}

    /**
     * Let the joining go, and draw the form with the address.
     *
     * @param  Request  $request  The press.
     * @param  string  $purchaseId  The purchase's id.
     */
    public function __invoke(Request $request, string $purchaseId): RedirectResponse|Response
    {
        $kept = $this->joining->kept($purchaseId);
        if ($kept === null || $kept->onRecord || $kept->planId === null) {
            return $this->joining->notHere();
        }
        $page = JoinSteps::purchasePage($this->urls, $purchaseId);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'cancelPurchase', ShowJoining::FORM, $page);
        }
        $canceled = $this->api->cancelPurchase($purchaseId, new CancelPurchaseRequest($kept->secret), $etag);
        if ($canceled instanceof Refusal) {
            return $this->outcome->refused($request, $canceled, 'cancelPurchase', ShowJoining::FORM, $page);
        }
        $this->purchases->forget($purchaseId, $page);
        if ($kept->email !== null) {
            $this->session->flash(ShowPlan::EMAIL_PUT_BACK, $kept->email);
        }

        return new RedirectResponse($this->urls->route('join.plan', ['planId' => $kept->planId], false), 303);
    }
}
