<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\SecondFactors;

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
 * `DELETE /portal/security/secondFactors/authenticators/{authenticatorId}`: remove one of one's own
 * authenticator apps (docs/design.md SEC-2, `removeAuthenticator`), which asks a reauthentication each time:
 * the reauthentication is asked and the press sent again once it is given ({@see FormOutcome::refused()}). What a
 * removal takes with it, the recovery codes with the last factor and a role's powers until another is set
 * up, is the server's to say and to do.
 */
final readonly class RemoveAuthenticator
{
    /** The form's name on How you sign in, for a refusal shown there. */
    public const string FORM = 'authenticators';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose app it is.
     * @param  FormOutcome  $outcome  Back to How you sign in, or on to give a reauthentication.
     * @param  UrlGenerator  $urls  How you sign in.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Remove the app.
     *
     * @param  Request  $request  The press.
     * @param  string  $authenticatorId  The app's id.
     */
    public function __invoke(Request $request, string $authenticatorId): RedirectResponse
    {
        $backTo = $this->urls->route('portal.security.signIn');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $removed = $this->api->removeAuthenticator($token->person->id, $authenticatorId);
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removeAuthenticator', self::FORM, $backTo, ['personId' => $token->person->id, 'authenticatorId' => $authenticatorId]);
        }

        return $this->outcome->done($request, $backTo, 'The app was removed. Its codes no longer work.');
    }
}
