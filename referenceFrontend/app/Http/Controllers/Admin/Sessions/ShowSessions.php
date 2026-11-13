<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\Sessions\SessionRefusals;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/sessions`: where the signed-in person is signed in, the device and when each was first
 * seen and last used, and the personal tokens they made, each list a page at a time by its own cursor
 * (docs/design.md SEC-21, API-18). From here they end one session or all of them, and make or revoke a
 * token.
 */
final readonly class ShowSessions
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $person  Whose sessions these are.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $person,
        private AdminAnswers $answers,
        private Factory $views,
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
            return $this->answers->refusedPage($token ?? SessionRefusals::unreadable(), 'readCurrentToken', 'Sign-in sessions');
        }
        $sessions = $this->api->listSignInSessions($token->personId, FormInput::query($request, 'cursor'));
        if ($sessions instanceof Refusal) {
            return $this->answers->refusedPage($sessions, 'listSignInSessions', 'Sign-in sessions');
        }
        $tokens = $this->api->listPersonalTokens($token->personId, FormInput::query($request, 'tokensCursor'));
        if ($tokens instanceof Refusal) {
            return $this->answers->refusedPage($tokens, 'listPersonalTokens', 'Sign-in sessions');
        }

        return new Response($this->views->make('admin.sessions.index', ['sessions' => $sessions, 'tokens' => $tokens])->render());
    }
}
