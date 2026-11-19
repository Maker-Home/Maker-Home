<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\DiscountCodes;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/discountCodes/{discountCodeId}/claims/{discountCodeClaimId}/release`: free a use of a
 * discount code that an order holds and will never charge nor end (docs/design.md PAY-17,
 * releaseDiscountCodeClaim). The order is not changed. The API asks a recent reauthentication, so the
 * first answer may draw the dialog that confirms it is you, and its one answer sends the press again.
 * Back on the page it was pressed on, where a refusal is drawn above the claims in the API's words: every
 * claim of the code, as the person had that list ({@see MoneyForms::backToList()}), or else the code's
 * page. So the press is answered in place on either (public/assets/parts.js).
 */
final readonly class ReleaseDiscountCodeClaim
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The code's page, and the list of its claims.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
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
        $backTo = MoneyForms::backToList($request, $this->urls->route('admin.discountCodes.claims', ['discountCodeId' => $discountCodeId]))
            ?? $this->urls->route('admin.discountCodes.show', ['discountCodeId' => $discountCodeId]);
        $released = $this->api->releaseDiscountCodeClaim($discountCodeClaimId);
        if ($released instanceof Refusal) {
            return $this->outcome->refused($request, $released, 'releaseDiscountCodeClaim', ShowDiscountCode::RELEASE_FORM, $backTo, ['discountCodeClaimId' => $discountCodeClaimId]);
        }

        return $this->outcome->done($request, $backTo, 'The use is released. It no longer counts against the code\'s limits.');
    }
}
