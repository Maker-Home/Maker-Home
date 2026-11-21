<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Purchases\DiscountCodeWords;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `DELETE /join/purchases/{purchaseId}/discountCode`: "Remove" under a discount code applied to a joining
 * (docs/design.md PAY-17, `clearPurchaseDiscountCode`), with the purchase's secret from the joining this
 * browser keeps. The server prices every line again without the code, and the join page draws the total it
 * answered. It acts in place, as Apply does ({@see ShowJoining::PRICE}); a refusal is drawn beside the
 * press in the server's words. A purchase this session did not start is the page that says so.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class RemoveJoiningCode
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
     * Remove the code.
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
            return $this->outcome->untagged($request, 'clearPurchaseDiscountCode', ShowJoining::CODE_FORM, $page);
        }
        $cleared = $this->api->clearPurchaseDiscountCode($purchaseId, $kept->secret, $etag);
        if ($cleared instanceof Refusal) {
            return $this->outcome->refused($request, $cleared, 'clearPurchaseDiscountCode', ShowJoining::CODE_FORM, $page);
        }

        return $this->outcome->done($request, $page, DiscountCodeWords::REMOVED);
    }
}
