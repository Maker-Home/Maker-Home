<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\PersonalToken;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\SignIn\TokenChoices;
use App\Support\Admin\FormInput;
use App\Support\Admin\Sessions\SessionRefusals;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/sessions`: where the signed-in person is signed in, the device and when each was first
 * seen and last used, and the personal tokens they made with what each can do, each list a page at a time
 * by its own cursor (docs/design.md SEC-21, API-18). What a token can do is put in words from the
 * server's list of the choices, read only where a token on the page is limited. From here they end one session or all of them, and make or revoke a
 * token.
 */
final readonly class ShowSessions
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $person  Whose sessions these are.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  TokenChoices  $choices  What each token can do, in words.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $person,
        private AdminAnswers $answers,
        private Factory $views,
        private TokenChoices $choices,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with each list's cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->answers->refusedPage($token ?? SessionRefusals::unreadable(), 'readCurrentToken', 'Your sign-ins');
        }
        $sessions = $this->pool->listSignInSessions($token->person->id, FormInput::query($request, 'cursor'), returnTotalSize: true)->answer();
        if ($sessions instanceof Refusal) {
            return $this->answers->refusedPage($sessions, 'listSignInSessions', 'Your sign-ins');
        }
        $tokens = $this->pool->listPersonalTokens($token->person->id, FormInput::query($request, 'tokensCursor'), returnTotalSize: true)->answer();
        if ($tokens instanceof Refusal) {
            return $this->answers->refusedPage($tokens, 'listPersonalTokens', 'Your sign-ins');
        }

        $choices = $this->choices->wordsFor($token->person->id, array_map(static fn (PersonalToken $personalToken): array => $personalToken->scopes, $tokens->items));

        return new Response($this->views->make('admin.sessions.index', ['sessions' => $sessions, 'tokens' => $tokens, 'choices' => $choices])->render());
    }
}
