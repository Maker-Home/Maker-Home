<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Security;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Contracts\AccessTokens;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\RespondsWith;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/security/sessions`: sign out everywhere, this browser included (docs/design.md POR-16,
 * SEC-21, `endAllSignInSessions`). Every token issued under each session ends at once; personal tokens do
 * not, each being revoked by itself (API-18). This browser is signed out too and goes to the public home
 * page, and the portal's script forgets what it kept on the phone as the form is sent (POR-3), the
 * badge's key among it. The server revokes every phone of the person's badge as it ends the sessions
 * (ACC-28, R30), so this asks for no revoke of its own.
 */
#[RespondsWith(PageReason::SignOut)]
final readonly class EndAllSignInSessions
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose sessions they are.
     * @param  AccessTokens  $tokens  Signs this browser out.
     * @param  FormOutcome  $outcome  Back to the security page on a refusal.
     * @param  UrlGenerator  $urls  The security page and the home page.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private AccessTokens $tokens,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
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
        $ended = $this->api->endAllSignInSessions($token->person->id);
        if ($ended instanceof Refusal) {
            return $this->outcome->refused($request, $ended, 'endAllSignInSessions', EndSignInSession::FORM, $backTo, ['personId' => $token->person->id]);
        }
        $this->tokens->refused();

        return new RedirectResponse($this->urls->route('public.home'), 303);
    }
}
