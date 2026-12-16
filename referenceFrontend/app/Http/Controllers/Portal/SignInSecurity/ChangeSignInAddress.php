<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\SignInSecurity;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\ApiClient\RequestOwnSignInAddressChangeRequest;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\SecurityForms;
use App\Support\Admin\FormInput;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/security/sign-in-address`: ask to change the address the person signs in with
 * (docs/design.md POR-16, SEC-59, SEC-20, D200, `requestOwnSignInAddressChange`). The one post gives the
 * reauthentication the page began and then asks the change, as {@see ChangePassword} does. The server sends a
 * link to the new address and answers the same for any address, so the sentence that follows says only
 * that a link was sent and what opening it does, and never whether the address is someone's.
 *
 * A refusal goes back to the form in the server's words, with the field at fault marked and only the
 * address typed put back: the password in use and the answer are secrets and are kept nowhere. A form
 * opened from the profile's Change carries {@see FROM_FIELD}, and goes back to its page and on to the
 * profile in place of Sign-in and security.
 */
final readonly class ChangeSignInAddress
{
    /** The operation the change is, and the reauthentication is asked for. */
    public const string OPERATION = 'requestOwnSignInAddressChange';

    /** The form's name on its page. */
    public const string FORM = 'signInAddress';

    /** The new address's field, as the operation names it. */
    public const string ADDRESS_FIELD = 'address';

    /** The field, and the page's query, that names the page the form was opened from. */
    public const string FROM_FIELD = 'from';

    /** {@see FROM_FIELD} of a form opened from the profile. */
    public const string FROM_PROFILE = 'profile';

    /** What the page the form goes on to says once the link is sent. */
    public const string SENT = 'Link sent';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose address it is.
     * @param  SecurityForms  $forms  Gives the reauthentication, and where the browser goes next.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private SecurityForms $forms,
        private UrlGenerator $urls,
    ) {}

    /**
     * Give the reauthentication, then ask the change.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $fromProfile = FormInput::text($request, self::FROM_FIELD) === self::FROM_PROFILE;
        $backTo = $this->urls->route('portal.security.signInAddress', $fromProfile ? [self::FROM_FIELD => self::FROM_PROFILE] : []);
        $address = FormInput::text($request, self::ADDRESS_FIELD);
        $putBack = [self::ADDRESS_FIELD];
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->forms->back($request, $this->forms->shown($token ?? PortalRefusals::unreadable(), 'readCurrentToken'), self::FORM, $backTo, $putBack);
        }
        $refused = $this->forms->prove($request, self::OPERATION);
        if ($refused !== null) {
            return $this->forms->back($request, $refused, self::FORM, $backTo, $putBack);
        }
        $asked = $this->api->requestOwnSignInAddressChange($token->person->id, new RequestOwnSignInAddressChangeRequest($address));
        if ($asked instanceof Refusal) {
            return $this->forms->back($request, $this->forms->shown($asked, self::OPERATION), self::FORM, $backTo, $putBack);
        }

        return $this->forms->done($this->urls->route($fromProfile ? 'portal.profile' : 'portal.security.signIn'), self::SENT, 'We sent a link to the new address. Your email changes once you open that link.');
    }
}
