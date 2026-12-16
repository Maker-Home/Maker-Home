<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\SecondFactors;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /portal/security/second-factors/authenticator-set-ups`: begin setting up an authenticator app
 * (docs/design.md SEC-2, `beginAuthenticatorSetUp`), which asks a reauthentication each time: the reauthentication is
 * asked and the press sent again once it is given ({@see FormOutcome::refused()}). The new secret, as text
 * and as a QR code, is on the page that answers this press and on no other, beside the form that confirms
 * the app with its first code: it is never put in the session, a log line, an address or a later page,
 * and the page is not stored. The form carries the set-up's id, which is not a secret.
 */
final readonly class BeginAuthenticatorSetUp
{
    /** The form's name on How you sign in, for a refusal shown there. */
    public const string FORM = 'addAuthenticator';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose app it is.
     * @param  FormOutcome  $outcome  Back to How you sign in, or on to give a reauthentication.
     * @param  UrlGenerator  $urls  How you sign in.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * Begin the set-up and show its secret, once.
     *
     * @param  Request  $request  The press.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $backTo = $this->urls->route('portal.security.signIn');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $begun = $this->api->beginAuthenticatorSetUp($token->person->id);
        if ($begun instanceof Refusal) {
            return $this->outcome->refused($request, $begun, 'beginAuthenticatorSetUp', self::FORM, $backTo, ['personId' => $token->person->id]);
        }

        return new Response($this->views->make('portal.secondFactors.setUp', [
            'setUpId' => $begun->setUpId,
            'secret' => $begun->secret,
            'qrCode' => 'data:image/svg+xml;base64,'.base64_encode($begun->qrCode),
            'expiresAt' => $begun->expiresAt,
            'faults' => new FormFaults,
        ])->render());
    }
}
