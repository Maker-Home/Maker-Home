<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Sessions;

use App\Contracts\People\PersonRepository;
use App\Contracts\Sessions\RegistrationDetails;
use App\Http\Requests\Sessions\ReadSessionNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Sessions\Session;
use App\Services\Lists\DayRanges;
use App\Services\Sessions\ProgramAudiences;
use App\Services\Sessions\SessionLists;
use App\Services\Sessions\SessionRules;
use App\Support\Api\Caller;

/**
 * Read where a session stands in the list of sessions (docs/design.md ADM-1, R526, API-25): the sessions before
 * and after it under the list's own span, states, filters and order, as listing sessions gives them to the
 * caller, its place and the total, so that a session's page can step through the list it was opened from,
 * drafts and private sessions included where the list holds them. Each neighbor is named by its title. The
 * list is worked out afresh and nothing is kept. A session that is no longer in the list keeps its place by
 * its own start.
 */
final readonly class ReadSessionNeighbors
{
    /**
     * @param  SessionLists  $lists  The list.
     * @param  SessionRules  $rules  Each neighbor's title, a session's its program's name.
     * @param  ProgramAudiences  $audiences  Whether the caller is a member, and whether they read every session, as the list asks them.
     * @param  PersonRepository  $people  The person signed in.
     * @param  RegistrationDetails  $registrations  The sessions the caller is registered for, for the filter of their own.
     * @param  DayRanges  $ranges  Resolves a preset of days.
     */
    public function __construct(
        private SessionLists $lists,
        private SessionRules $rules,
        private ProgramAudiences $audiences,
        private PersonRepository $people,
        private RegistrationDetails $registrations,
        private DayRanges $ranges,
    ) {}

    /**
     * The session's place.
     *
     * @param  ReadSessionNeighborsRequest  $request  The list's span and filters.
     * @param  Session  $sessionId  The session the path named.
     */
    public function __invoke(ReadSessionNeighborsRequest $request, Session $sessionId): ListNeighbors
    {
        $caller = Caller::of($request);
        $personId = $caller->signedInPersonId();
        $person = $personId === null ? null : $this->people->find($personId->value);
        $filter = $request->filter($this->ranges);
        $own = $filter->mine && $person !== null ? $this->registrations->listRegisteredSessionKeys($person) : [];
        $neighbors = $this->lists->calendarNeighbors($filter, $sessionId, $this->audiences->viewerOf($caller)->isMember(), $own, $this->audiences->readsEverySession($caller));
        $rules = $this->rules->of(array_values(array_filter([$neighbors->previous, $neighbors->next], static fn (mixed $session): bool => $session instanceof Session)));

        return ListNeighbors::of($neighbors->map(static fn (Session $session): ListNeighbor => new ListNeighbor($session->publicId(), $rules[$session->id]->title)));
    }
}
