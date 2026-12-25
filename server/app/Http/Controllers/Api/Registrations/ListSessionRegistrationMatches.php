<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\Registrations\ListSessionRegistrationMatchesRequest;
use App\Http\Resources\Registrations\RegistrationMatchList;
use App\Models\Sessions\Session;
use App\Services\Registrations\RegistrationSearch;
use App\Support\Api\Caller;

/**
 * List the registrations for a session that match a name as it is typed at check-in (EVT-9, HW-11): at
 * most five confirmed registrations whose person's display name has a word that starts with what was
 * typed, by name, each by a reference whose name is the person's, shortened, for a tap that checks the
 * person in. A lookup a protection caps answers its cap and no cursor. A
 * check-in tablet pointed at the session, an instructor of the session and an admin who checks people in
 * to every session may use it. Nothing is listed without a name, and a person the roster does not give the
 * caller is not listed.
 */
final readonly class ListSessionRegistrationMatches
{
    /**
     * @param  RegistrationSearch  $search  Finds the matches.
     */
    public function __construct(private RegistrationSearch $search) {}

    /**
     * The matches.
     *
     * @param  ListSessionRegistrationMatchesRequest  $request  What was typed.
     * @param  Session  $sessionId  The class the path names.
     */
    public function __invoke(ListSessionRegistrationMatchesRequest $request, Session $sessionId): RegistrationMatchList
    {
        return new RegistrationMatchList($this->search->matching(Caller::of($request), $sessionId, $request->name()));
    }
}
