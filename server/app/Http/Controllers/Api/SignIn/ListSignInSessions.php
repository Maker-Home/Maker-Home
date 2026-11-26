<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\SignIn\SignInSession;
use App\Http\Resources\SignIn\SignInSessionList;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession as SignInSessionRecord;
use App\Services\SignIn\SignInSessionService;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List a person's sign-in sessions (docs/design.md SEC-21, POR-16): where they are signed in, the
 * device, and when each was first seen and last used. Their personal tokens are listed apart.
 */
final readonly class ListSignInSessions
{
    /**
     * @param  SignInSessionService  $sessions  The sessions, and when each was last used.
     */
    public function __construct(
        private SignInSessionService $sessions,
    ) {}

    /**
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named, whom the caller reaches.
     * @return SignInSessionList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): SignInSessionList|Refusal
    {
        $page = $this->sessions->page($personId, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        $current = Caller::of($request)->signInSessionId?->value;
        // When each was last used is read once for the page.
        $used = $this->sessions->usedAtOfMany($page->items);

        return new SignInSessionList(array_map(fn (SignInSessionRecord $session): SignInSession => new SignInSession(
            $session->publicId(),
            $session->device,
            $session->created_at,
            $used[$session->id] ?? $session->created_at,
            $session->public_id === $current,
            $personId->publicId(),
        ), $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
