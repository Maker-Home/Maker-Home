<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Security;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use App\Support\FrontendWiring;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/security`: where the person is signed in, with the device and when each was first seen and
 * last used, and the personal tokens they made, each list a page at a time by its own cursor
 * (docs/design.md POR-16, SEC-21, API-18). From here they end one session or all of them, make a token or
 * revoke one, and go to the server's own security page, where everything about how they sign in is done:
 * the password, the sign-in address and the second factor (API-13).
 */
final readonly class ShowSecurity
{
    /** The server's security page, under the sign-in pages' address. */
    public const string SERVER_SECURITY_PATH = '/signIn/security';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose sessions these are.
     * @param  PortalAnswers  $answers  The page when the API refuses.
     * @param  FrontendWiring  $wiring  The sign-in pages' address.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private FrontendWiring $wiring,
        private Session $session,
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
            return $this->answers->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', 'Security');
        }
        $sessions = $this->api->listSignInSessions($token->personId, FormInput::query($request, 'cursor'));
        if ($sessions instanceof Refusal) {
            return $this->answers->refusedPage($sessions, 'listSignInSessions', 'Security');
        }
        $tokens = $this->api->listPersonalTokens($token->personId, FormInput::query($request, 'tokensCursor'));
        if ($tokens instanceof Refusal) {
            return $this->answers->refusedPage($tokens, 'listPersonalTokens', 'Security');
        }

        return new Response($this->views->make('portal.security.show', [
            'sessions' => $sessions,
            'tokens' => $tokens,
            'faults' => FormFaults::fromSession($this->session),
            'serverSecurity' => $this->wiring->signInUrl().self::SERVER_SECURITY_PATH,
        ])->render());
    }
}
