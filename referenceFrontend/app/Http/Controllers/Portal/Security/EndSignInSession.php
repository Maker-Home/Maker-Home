<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Security;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Contracts\AccessTokens;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\BadgeSignOut;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\RespondsWith;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/security/sessions/{signInSessionId}`: end one of the person's sign-in sessions, and every
 * token issued under it (docs/design.md POR-16, SEC-21, `endSignInSession`). Another browser's session is
 * ended in place, behind an "are you sure" on its row, and the page's list of sessions is drawn again
 * without it; a refusal is drawn at the top of that list in the API's words. Ending the session this
 * browser is signed in with signs this browser out too, and goes to the public home page as a page of its
 * own; the portal's script forgets what it kept on the phone as the form is sent (POR-3), and this phone's
 * badge is revoked first (ACC-28).
 */
#[RespondsWith(PageReason::SignOut)]
final readonly class EndSignInSession
{
    /** The form's name on the security page. */
    public const string FORM = 'sessions';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose session it is, and which is this browser's.
     * @param  AccessTokens  $tokens  Signs this browser out when its own session ends.
     * @param  FormOutcome  $outcome  Back to the security page.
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
     * End the session.
     *
     * @param  Request  $request  The form.
     * @param  string  $signInSessionId  The session's id.
     */
    public function __invoke(Request $request, string $signInSessionId): RedirectResponse
    {
        $backTo = $this->urls->route('portal.security');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        if ($token->signInSessionId === $signInSessionId) {
            $this->badge->revokeNamedIn($request);
        }
        $ended = $this->api->endSignInSession($token->person->id, $signInSessionId);
        if ($ended instanceof Refusal) {
            return $this->outcome->refused($request, $ended, 'endSignInSession', self::FORM, $backTo, ['personId' => $token->person->id, 'signInSessionId' => $signInSessionId]);
        }
        if ($token->signInSessionId === $signInSessionId) {
            $this->tokens->refused();

            return new RedirectResponse($this->urls->route('public.home'), 303);
        }

        return $this->outcome->shown($request, $backTo, ShowSecurity::SESSIONS);
    }
}
