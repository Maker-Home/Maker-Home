<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Security;

use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Services\SignIn\TokenChoices;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/security`: where the person is signed in, with the device and when each was first seen and
 * last used, the phones with their badge, and the personal tokens they made with what each can do, each
 * list a page at a time by its own cursor, and the choices of what a new token can do as the server lists
 * them for this person (docs/design.md POR-5, POR-16, SEC-21, API-18). From here they end one session or all
 * of them, revoke a phone, and make a token or revoke one. How they sign in, the password, the sign-in address and the second factors, is
 * the tab beside this one (App\Http\Controllers\Portal\SignInSecurity\ShowSignInSecurity).
 */
final readonly class ShowSecurity
{
    /** The page's title, which is its tab's. */
    public const string TITLE = 'Where you are signed in';

    /** The browsers and devices, a part of the page that its own pager redraws in place. */
    public const string SESSIONS = 'securitySessions';

    /** The phones with the badge, a part of the page that its own pager redraws in place. */
    public const string PHONES = 'securityPhones';

    /** The list of personal tokens, without the form that makes one, a part of the page that its own pager redraws in place. */
    public const string TOKENS = 'securityTokens';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  Whose sessions these are.
     * @param  PortalResponses  $responses  The page when the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     * @param  TokenChoices  $choices  What a token can do, offered and in words.
     */
    public function __construct(
        private ApiPool $pool,
        private PortalPerson $person,
        private PortalResponses $responses,
        private Session $session,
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
            return $this->responses->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::TITLE);
        }
        $askedSessions = $this->pool->listSignInSessions($token->person->id, FormInput::query($request, 'cursor'), returnTotalSize: true);
        $askedPhones = $this->pool->listBadgeEnrollments($token->person->id, FormInput::query($request, 'phonesCursor'), returnTotalSize: true);
        $askedTokens = $this->pool->listPersonalTokens($token->person->id, FormInput::query($request, 'tokensCursor'), returnTotalSize: true);
        $sessions = $askedSessions->answer();
        if ($sessions instanceof Refusal) {
            return $this->responses->refusedPage($sessions, 'listSignInSessions', self::TITLE);
        }
        $phones = $askedPhones->answer();
        if ($phones instanceof Refusal) {
            return $this->responses->refusedPage($phones, 'listBadgeEnrollments', self::TITLE);
        }
        $tokens = $askedTokens->answer();
        if ($tokens instanceof Refusal) {
            return $this->responses->refusedPage($tokens, 'listPersonalTokens', self::TITLE);
        }
        $choices = $this->choices->of($token->person->id);
        if ($choices instanceof Refusal) {
            return $this->responses->refusedPage($choices, 'listPersonalTokenScopes', self::TITLE);
        }

        return new Response($this->views->make('portal.security.show', [
            'sessions' => $sessions,
            'phones' => $phones,
            'tokens' => $tokens,
            'choices' => $choices,
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}
