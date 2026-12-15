<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\Registrations\SearchSessionRegistrationsRequest;
use App\Http\Resources\Registrations\RegistrationMatchList;
use App\Models\Sessions\Session;
use App\Services\Registrations\RegistrationSearch;
use App\Support\Api\Caller;

/**
 * Find a person registered for a session by their name as it is typed at check-in (docs/design.md EVT-9,
 * HW-11): at most five confirmed registrations whose person's display name has a word that starts with
 * what was typed, by name, each its id and the name shortened, for a tap that checks the person in. It is
 * how a check-in tablet left at the room finds a name without the roster, and an instructor of the session
 * or an admin who checks people in to every session may use it too. Nothing is listed without a name, and
 * a person the roster does not give the caller is not listed.
 */
final readonly class SearchSessionRegistrations
{
    /**
     * @param  RegistrationSearch  $search  Finds the matches.
     */
    public function __construct(private RegistrationSearch $search) {}

    /**
     * The matches.
     *
     * @param  SearchSessionRegistrationsRequest  $request  What was typed.
     * @param  Session  $sessionId  The class the path names.
     */
    public function __invoke(SearchSessionRegistrationsRequest $request, Session $sessionId): RegistrationMatchList
    {
        return new RegistrationMatchList($this->search->matching(Caller::of($request), $sessionId, $request->name()));
    }
}
