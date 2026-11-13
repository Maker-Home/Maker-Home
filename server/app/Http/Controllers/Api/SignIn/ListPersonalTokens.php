<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\SignIn\PersonalToken;
use App\Http\Resources\SignIn\PersonalTokenList;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Services\SignIn\PersonalTokenService;
use App\Services\SignIn\SignInSessionService;
use App\Support\Refusal;

/**
 * List a person's personal tokens (docs/design.md API-18, SEC-21): each with its name, when it was made
 * and last used, and when it ends. The tokens themselves are never listed.
 */
final readonly class ListPersonalTokens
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
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named, whom the caller reaches.
     * @return PersonalTokenList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): PersonalTokenList|Refusal
    {
        $page = $this->tokens->page($personId, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new PersonalTokenList(array_map(fn (SignInSession $token): PersonalToken => PersonalToken::of($token, $this->sessions->usedAt($token)), $page->items), $page->nextCursor);
    }
}
