<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Contracts\AccessTokens;
use App\Enums\PageReason;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\BadgeSignOut;
use App\Support\Admin\AnswersWith;
use App\Support\Admin\Sessions\SessionRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/sessions/{signInSessionId}`: end one of the signed-in person's sign-in sessions, and
 * every token issued under it (`endSignInSession`, docs/design.md SEC-21, SEC-19). Ending the session this
 * browser is signed in with signs this browser out too, and goes to the home page; this phone's badge,
 * which the form names, is revoked first (ACC-28).
 */
#[AnswersWith(PageReason::SignOut)]
final readonly class EndSignInSession
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $person  Whose session it is, and which is this browser's.
     * @param  AccessTokens  $tokens  Signs this browser out when its own session ends.
     * @param  AdminAnswers  $answers  Back to the sessions.
     * @param  RefusalsForPeople  $refusals  The refusal when the token cannot be read.
     * @param  UrlGenerator  $urls  The sessions' page.
     * @param  BadgeSignOut  $badge  Revokes this phone's badge as this browser is signed out.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $person,
        private AccessTokens $tokens,
        private AdminAnswers $answers,
        private RefusalsForPeople $refusals,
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
        $backTo = $this->urls->route('admin.sessions.index');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->answers->back($this->refusals->forPerson($token ?? SessionRefusals::unreadable(), 'readCurrentToken'), $request, $backTo, ShowSessions::endForm($signInSessionId));
        }
        if ($token->signInSessionId === $signInSessionId) {
            $this->badge->revokeNamedIn($request);
        }
        $ended = $this->api->endSignInSession($token->person->id, $signInSessionId);
        if ($ended instanceof Refusal) {
            return $this->answers->actionRefused($ended, 'endSignInSession', ['personId' => $token->person->id, 'signInSessionId' => $signInSessionId], $request, $backTo, ShowSessions::endForm($signInSessionId));
        }
        if ($token->signInSessionId === $signInSessionId) {
            $this->tokens->refused();

            return new RedirectResponse($this->urls->route('public.home'));
        }

        return $this->answers->shown($this->urls->route('admin.sessions.index'), 'sessionsList');
    }
}
