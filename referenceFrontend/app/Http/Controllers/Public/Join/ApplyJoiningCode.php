<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SetPurchaseDiscountCodeRequest;
use App\Services\Admin\FormOutcome;
use App\Services\Purchases\DiscountCodeWords;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `PUT /join/purchases/{purchaseId}/discountCode`: "Apply" under what a joining pays (docs/design.md
 * PAY-17, R622, `setPurchaseDiscountCode`). The code typed is sent once, with the purchase's secret from
 * the joining this browser keeps, never from the request; the server prices every line again, and the
 * join page then draws its lines, its discounts and the total it answered. It acts in place
 * (public/assets/parts.js), redrawing what is paid and the button that pays ({@see ShowJoining::PRICE}).
 * Whether the code can be used is the server's: a refusal, a guess past the server's limit among them, is
 * drawn under the field in the server's words, with what was typed put back. A purchase this session did
 * not start is the page that says so, and nothing is sent.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class ApplyJoiningCode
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
     * Apply the code.
     *
     * @param  Request  $request  The press, with the code typed.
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
            return $this->outcome->untagged($request, 'setPurchaseDiscountCode', ShowJoining::CODE_FORM, $page);
        }
        $set = $this->api->setPurchaseDiscountCode($purchaseId, new SetPurchaseDiscountCodeRequest($kept->secret, DiscountCodeWords::typed($request)), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setPurchaseDiscountCode', ShowJoining::CODE_FORM, $page);
        }

        return $this->outcome->done($request, $page, DiscountCodeWords::APPLIED);
    }
}
