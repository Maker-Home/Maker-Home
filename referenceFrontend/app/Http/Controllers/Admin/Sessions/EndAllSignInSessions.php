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
use App\Support\Admin\AnswersWith;
use App\Support\Admin\Sessions\SessionRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/sessions`: sign out everywhere, this browser included (`endAllSignInSessions`,
 * docs/design.md SEC-21). Every token issued under each session ends at once; personal tokens do not, a
 * member revoking each by itself (API-18). This browser is signed out too, and goes to the home page.
 */
#[AnswersWith(PageReason::SignOut)]
final readonly class EndAllSignInSessions
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $person  Whose sessions they are.
     * @param  AccessTokens  $tokens  Signs this browser out.
     * @param  AdminAnswers  $answers  Back to the sessions.
     * @param  RefusalsForPeople  $refusals  The refusal when the token cannot be read.
     * @param  UrlGenerator  $urls  The home page.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $person,
        private AccessTokens $tokens,
        private AdminAnswers $answers,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
    ) {}

    /**
     * End every session.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('admin.sessions.index');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->answers->back($this->refusals->forPerson($token ?? SessionRefusals::unreadable(), 'readCurrentToken'), $request, $backTo);
        }
        $ended = $this->api->endAllSignInSessions($token->person->id);
        if ($ended instanceof Refusal) {
            return $this->answers->actionRefused($ended, 'endAllSignInSessions', ['personId' => $token->person->id], $request, $backTo);
        }
        $this->tokens->refused();

        return new RedirectResponse($this->urls->route('public.home'));
    }
}
