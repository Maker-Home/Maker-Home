<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\DiscountCodes;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/discountCodes/{discountCodeId}/claims/{discountCodeClaimId}/release`: free a use of a
 * discount code that an order holds and will never charge nor end (docs/design.md PAY-17,
 * releaseDiscountCodeClaim). The order is not changed. The API asks a recent reauthentication, so the
 * first answer may draw the dialog that confirms it is you, and its one answer sends the press again.
 * Back on the code's page, where a refusal is drawn above the claims in the API's words, with the list of
 * its claims as the person had it, its filter and its page ({@see MoneyForms::backToList()}). So the press
 * is answered in place (public/assets/parts.js).
 */
final readonly class ReleaseDiscountCodeClaim
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The code's page, which holds the list of its claims.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The press, which carries nothing but its token.
     * @param  string  $discountCodeId  The code's id, from the path.
     * @param  string  $discountCodeClaimId  The claim's id, from the path.
     */
    public function __invoke(Request $request, string $discountCodeId, string $discountCodeClaimId): RedirectResponse
    {
        // Back to the page as it was sent from, its claims' filters and page kept, or else as it was opened.
        $backTo = MoneyForms::backToList($request, $this->urls->route('admin.discountCodes.show', ['discountCodeId' => $discountCodeId]))
            ?? $this->urls->route('admin.discountCodes.show', ['discountCodeId' => $discountCodeId, ...OpenedFrom::keptOrSent($request)]);
        if ($this->access->knownNotPermitted('releaseDiscountCodeClaim')) {
            return $this->outcome->notPermitted($request, ShowDiscountCode::RELEASE_FORM, $backTo);
        }
        $released = $this->api->releaseDiscountCodeClaim($discountCodeClaimId);
        if ($released instanceof Refusal) {
            return $this->outcome->refused($request, $released, 'releaseDiscountCodeClaim', ShowDiscountCode::RELEASE_FORM, $backTo, ['discountCodeClaimId' => $discountCodeClaimId]);
        }

        return $this->outcome->done($request, $backTo, 'The use is released. It no longer counts against the code\'s limits.');
    }
}
