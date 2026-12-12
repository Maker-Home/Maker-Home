<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Http\Requests\SignIn\ListAllPersonalTokensRequest;
use App\Http\Resources\SignIn\PersonalTokenList;
use App\Services\SignIn\PersonalTokenService;
use App\Services\SignIn\SignInSessionService;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List every personal token there is (docs/design.md API-18, SEC-21): the admin's page of apps and keys
 * draws it, so an admin sees which tokens of people can call the API and revokes one with
 * `revokePersonalToken`. Each is a token that has not ended and is not revoked, with whose it is, its
 * name, what it may do, when it was made, when it ends and when it was last used, the newest first; never
 * the token. A token is listed only where the caller is shown its person's sign-in, as the list of one
 * person's tokens is, and the tokens of anyone else are left out before the list is paged.
 */
final readonly class ListAllPersonalTokens
{
    /**
     * @param  PersonalTokenService  $tokens  The personal tokens.
     * @param  SignInSessionService  $sessions  When each was last used.
     */
    public function __construct(
        private PersonalTokenService $tokens,
        private SignInSessionService $sessions,
    ) {}

    /**
     * One page of them.
     *
     * @param  ListAllPersonalTokensRequest  $request  The filter and the page.
     * @return PersonalTokenList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListAllPersonalTokensRequest $request): PersonalTokenList|Refusal
    {
        $page = $this->tokens->pageOfEveryone($request->personId(), $request->page(), Caller::of($request));
        if ($page instanceof Refusal) {
            return $page;
        }

        return PersonalTokenList::of($page, $this->sessions->usedAtOfMany($page->items));
    }
}
