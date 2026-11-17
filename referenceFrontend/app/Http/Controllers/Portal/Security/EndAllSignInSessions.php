<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Security;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Contracts\AccessTokens;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\BadgeSignOut;
use App\Services\Portal\PortalPerson;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/security/sessions`: sign out everywhere, this browser included (docs/design.md POR-16,
 * SEC-21, `endAllSignInSessions`). Every token issued under each session ends at once; personal tokens do
 * not, each being revoked by itself (API-18). This browser is signed out too and goes to the public home
 * page, and the portal's script forgets what it kept on the phone as the form is sent (POR-3), and this phone's
 * badge is revoked first (ACC-28).
 */
final readonly class EndAllSignInSessions
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose sessions they are.
     * @param  AccessTokens  $tokens  Signs this browser out.
     * @param  FormOutcome  $outcome  Back to the security page on a refusal.
     * @param  UrlGenerator  $urls  The security page and the home page.
     * @param  BadgeSignOut  $badge  Revokes this phone's badge as this browser is signed out.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private AccessTokens $tokens,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private BadgeSignOut $badge,
    ) {}

    /**
     * End every session.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('portal.security');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', EndSignInSession::FORM, $backTo);
        }
        $this->badge->revokeNamedIn($request);
        $ended = $this->api->endAllSignInSessions($token->personId);
        if ($ended instanceof Refusal) {
            return $this->outcome->refused($request, $ended, 'endAllSignInSessions', EndSignInSession::FORM, $backTo, ['personId' => $token->personId]);
        }
        $this->tokens->refused();

        return new RedirectResponse($this->urls->route('public.home'), 303);
    }
}
