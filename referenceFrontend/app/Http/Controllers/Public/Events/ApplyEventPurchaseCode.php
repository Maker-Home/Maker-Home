<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SetPurchaseDiscountCodeRequest;
use App\Services\Admin\FormOutcome;
use App\Services\Purchases\DiscountCodeWords;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /events/{eventId}/purchases/{purchaseId}/discountCode`: "Apply" on the held step of the
 * nonmember's side (docs/design.md PAY-17, R622, `setPurchaseDiscountCode`). The code typed is sent once,
 * with the purchase's secret this browser keeps ({@see HeldPurchases::secretOf()}), never from the
 * request; the server prices every line again, and the side then draws the total and the discounts it
 * answered. It acts in place on the event's page and in the calendar's panel alike, redrawing the side
 * ({@see NonmemberSide::PART}). Whether the code can be used is the server's: a refusal, a guess past the
 * server's limit among them, is drawn beside the field in the server's words, with what was typed put
 * back. A purchase this browser does not hold sends nothing and goes back to the event's page, as the
 * other presses of the held step do.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class ApplyEventPurchaseCode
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
     * Apply the code.
     *
     * @param  Request  $request  The form, with the code typed.
     * @param  string  $eventId  The event's id, from the path.
     * @param  string  $purchaseId  The purchase's id, from the path.
     */
    public function __invoke(Request $request, string $eventId, string $purchaseId): RedirectResponse
    {
        $backTo = $this->urls->route('events.event', ['eventId' => $eventId]);
        $secret = $this->held->secretOf($eventId, $purchaseId);
        if ($secret === null) {
            return $this->outcome->shown($request, $backTo, NonmemberSide::PART);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setPurchaseDiscountCode', NonmemberSide::CODE_FORM, $backTo);
        }
        $set = $this->api->setPurchaseDiscountCode($purchaseId, new SetPurchaseDiscountCodeRequest($secret, DiscountCodeWords::typed($request)), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setPurchaseDiscountCode', NonmemberSide::CODE_FORM, $backTo);
        }

        return $this->outcome->shown($request, $backTo, NonmemberSide::PART);
    }
}
