<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\SignIn\PersonalTokenList;
use App\Models\People\Person;
use App\Services\SignIn\PersonalTokensInclude;
use App\Support\Refusal;

/**
 * List a person's personal tokens (docs/design.md API-18, SEC-21): each with whose it is, its name, when it
 * was made and last used, and when it ends, the newest first. The tokens themselves are never listed.
 */
final readonly class ListPersonalTokens
{
    /**
     * @param  PersonalTokensInclude  $tokens  Builds a page, as the include of the person's read does.
     */
    public function __construct(private PersonalTokensInclude $tokens) {}

    /**
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named, whom the caller reaches.
     * @return PersonalTokenList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): PersonalTokenList|Refusal
    {
        return $this->tokens->page($personId, $request->page());
    }
}
