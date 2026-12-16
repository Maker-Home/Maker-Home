<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\SignInSecurity;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Services\Portal\SecurityForms;
use App\Support\Admin\FormFaults;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/security/sign-in-address`: the form that asks to change the address the person signs in
 * with (docs/design.md POR-16, SEC-59, D200). The page reads the address and whether a change waits for
 * the undo of the last one (`readSignInSecurity`): while it waits the page says until when and draws no
 * form, since the server refuses the change then. Otherwise it begins the reauthentication the change asks
 * (`beginReauthentication` for `requestOwnSignInAddressChange`), and the form carries its ways beside the new
 * address, so one post gives the reauthentication and asks the change ({@see ChangeSignInAddress}). Where the post
 * before gave the reauthentication and the change was refused, no reauthentication is begun and the page says the one given
 * still counts. After a refusal only the address typed is put back. Opened from the profile's Change
 * ({@see ChangeSignInAddress::FROM_FIELD}), its way back is the profile, and the form carries that on.
 */
final readonly class ShowSignInAddressForm
{
    /** The page's title. */
    public const string TITLE = 'Change your email';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose address it is.
     * @param  SecurityForms  $forms  Begins the reauthentication.
     * @param  PortalResponses  $responses  The page when the API refuses.
     * @param  Session  $session  What the last post left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private SecurityForms $forms,
        private PortalResponses $responses,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, which may name the page it was opened from.
     */
    public function __invoke(Request $request): Response
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->responses->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::TITLE);
        }
        $security = $this->api->readSignInSecurity($token->person->id);
        if ($security instanceof Refusal) {
            return $this->responses->refusedPage($security, 'readSignInSecurity', self::TITLE);
        }
        $reauthentication = null;
        if ($security->signInAddressChangeWaitsUntil === null && ! $this->forms->reauthenticated(ChangeSignInAddress::OPERATION)) {
            $reauthentication = $this->forms->begin(ChangeSignInAddress::OPERATION, $token->person->id);
            if ($reauthentication instanceof Refusal) {
                return $this->responses->refusedPage($reauthentication, 'beginReauthentication', self::TITLE);
            }
        }

        return new Response($this->views->make('portal.signInSecurity.signInAddress', [
            'security' => $security,
            'reauthentication' => $reauthentication,
            'faults' => FormFaults::fromSession($this->session),
            'fromProfile' => $request->query(ChangeSignInAddress::FROM_FIELD) === ChangeSignInAddress::FROM_PROFILE,
        ])->render());
    }
}
