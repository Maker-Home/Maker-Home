<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\SignIn\SignInSessionList;
use App\Models\People\Person;
use App\Services\SignIn\SignInSessionsInclude;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List a person's sign-in sessions (docs/design.md SEC-21, POR-16): where they are signed in, the
 * device, and when each was first seen and last used. Their personal tokens are listed apart.
 */
final readonly class ListSignInSessions
{
    /**
     * @param  SignInSessionsInclude  $sessions  Builds a page, as the include of the person's read does.
     */
    public function __construct(private SignInSessionsInclude $sessions) {}

    /**
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named, whom the caller reaches.
     * @return SignInSessionList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): SignInSessionList|Refusal
    {
        return $this->sessions->page($personId, $request->page(), Caller::of($request));
    }
}
