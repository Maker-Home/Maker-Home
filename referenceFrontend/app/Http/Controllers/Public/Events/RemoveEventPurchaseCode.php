<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Purchases\DiscountCodeWords;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /events/{eventId}/purchases/{purchaseId}/discountCode`: "Remove" under a discount code applied
 * on the held step of the nonmember's side (docs/design.md PAY-17, `clearPurchaseDiscountCode`), with the
 * purchase's secret this browser keeps. The server prices every line again without the code, and the side
 * draws the total it answered. It acts in place, as Apply does ({@see NonmemberSide::PART}); a refusal is
 * drawn beside the press in the server's words. A purchase this browser does not hold sends nothing and
 * goes back to the event's page.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class RemoveEventPurchaseCode
{
    /**
     * @param  ApiClient  $api  The API, with no person's token for a visitor.
     * @param  HeldPurchases  $held  The purchase's secret.
     * @param  FormOutcome  $outcome  Back to the event's page.
     * @param  UrlGenerator  $urls  The event's page.
     */
    public function __construct(
        private ApiClient $api,
        private HeldPurchases $held,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Remove the code.
     *
     * @param  Request  $request  The form.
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
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'clearPurchaseDiscountCode', NonmemberSide::CODE_FORM, $backTo);
        }
        $cleared = $this->api->clearPurchaseDiscountCode($purchaseId, $secret, $etag);
        if ($cleared instanceof Refusal) {
            return $this->outcome->refused($request, $cleared, 'clearPurchaseDiscountCode', NonmemberSide::CODE_FORM, $backTo);
        }

        return $this->outcome->done($request, $backTo, DiscountCodeWords::REMOVED);
    }
}
