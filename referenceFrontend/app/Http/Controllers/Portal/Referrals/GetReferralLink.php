<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Referrals;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/referrals/code`: "Get my link" on the member's Referrals page (docs/design.md REF-1,
 * `setReferralCode`), which makes their referral code where they have none and answers the one they have
 * otherwise. It acts in place: back to the page, whose card of the link draws the link with Copy, or the
 * server's refusal in its words.
 */
final readonly class GetReferralLink
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose code it is.
     * @param  FormOutcome  $outcome  Back to the page.
     * @param  UrlGenerator  $urls  The page.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Make the code.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $page = $this->urls->route('portal.referrals');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', ShowReferrals::FORM, $page);
        }
        $made = $this->api->setReferralCode($token->person->id);
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'setReferralCode', ShowReferrals::FORM, $page);
        }

        return $this->outcome->done($request, $page, 'Your referral link is ready.');
    }
}
