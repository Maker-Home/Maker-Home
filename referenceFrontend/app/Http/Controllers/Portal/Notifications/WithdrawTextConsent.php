<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Notifications;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\RecordTags;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/notifications/texts`: withdraw the consent to texts (docs/design.md MSG-9,
 * `withdrawTextConsent`), from the "are you sure" on the Notifications page. No text is sent from then on.
 * Withdrawing a consent that does not stand changes nothing. Either way the browser goes back to the
 * page, which says so, or shows the API's refusal in the consent's card. It goes with the version tag of
 * the consent the box was drawn with ({@see RecordTags}).
 */
final readonly class WithdrawTextConsent
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose consent it is.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The Notifications page.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $page = $this->urls->route('portal.notifications');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', ShowNotifications::TEXT_FORM, $page);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'withdrawTextConsent', ShowNotifications::TEXT_FORM, $page);
        }
        $withdrawn = $this->api->withdrawTextConsent($token->person->id, $etag);
        if ($withdrawn instanceof Refusal) {
            return $this->outcome->refused($request, $withdrawn, 'withdrawTextConsent', ShowNotifications::TEXT_FORM, $page);
        }

        return $this->outcome->done($request, $page, 'You withdrew your consent to texts. No texts will be sent to you.');
    }
}
