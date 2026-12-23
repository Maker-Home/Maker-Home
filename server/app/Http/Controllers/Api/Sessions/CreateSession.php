<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Sessions;

use App\Contracts\Authorizer;
use App\Contracts\People\PersonRepository;
use App\Contracts\Sessions\ProgramRepository;
use App\Enums\Catalogue\Permission;
use App\Http\Middleware\ResolveInputIds;
use App\Http\Requests\Sessions\CreateSessionRequest;
use App\Http\Requests\Sessions\SessionAccessFields;
use App\Http\Resources\Calendar\Session as SessionResource;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\SessionListings\SessionListingChoices;
use App\Services\Sessions\SessionAccessPlaces;
use App\Services\Sessions\SessionReadResources;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionScheduling;
use App\Support\Api\Caller;
use App\Support\Api\InputRecords;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Programs\ProgramForAudience;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Make a session of a program (EVT-1, EVT-5, EVT-11, EVT-12, EVT-15, EVT-25, EVT-26, EVT-28, EVT-29), as a
 * child is made under its parent, by who calls: an admin who may make every session makes a draft or a
 * private session, and an instructor on the program's list of instructors schedules a published session of it.
 *
 * An admin's session is filled, where the call leaves a fact out, from a previous session where one is named,
 * else from the program, and is then the session's own; a private session holds its area and is never
 * published. It holds the areas it books, and one held by another session at the time is answered as a
 * double booking naming that session, saved only where the caller says to save it anyway. Where it is posted
 * when published is written with it, or taken from the previous session where none is sent (EVT-13, EVT-38);
 * what its registrations open is sent as a change sends it (EVT-34), each area and tool one the caller may
 * see. An instructor sends its start, its end and its areas alone, within the bounds of EVT-11 and the day's
 * number, and it is published at once with them as its instructor and the events role told; any other field
 * asks the events role. The idempotency key is required, so a session sent twice is made once. It answers
 * the session as reading it gives it to the caller.
 */
final readonly class CreateSession
{
    /**
     * @param  SessionRepository  $repository  The sessions.
     * @param  SessionReadResources  $resources  The answer, as reading the session gives it to the caller.
     * @param  SessionListingChoices  $choices  Where it is posted.
     * @param  ConnectionResolverInterface  $connections  The transaction the session and its choices are written in. Its default connection is asked at each call.
     * @param  SessionAccessPlaces  $places  Finds each place its registrations open and asks whether the caller reaches it.
     * @param  ProgramRepository  $programs  The program the path names.
     * @param  Authorizer  $permissions  Whether the caller makes every session, or schedules as an instructor.
     * @param  SessionScheduling  $scheduling  An instructor's scheduling.
     * @param  PersonRepository  $people  The instructor's person.
     */
    public function __construct(
        private SessionRepository $repository,
        private SessionReadResources $resources,
        private SessionListingChoices $choices,
        private ConnectionResolverInterface $connections,
        private SessionAccessPlaces $places,
        private ProgramRepository $programs,
        private Authorizer $permissions,
        private SessionScheduling $scheduling,
        private PersonRepository $people,
    ) {}

    /**
     * Make it.
     *
     * @param  CreateSessionRequest  $request  The session, and the request, which names the caller.
     * @param  Program|ProgramForAudience  $programId  The program the path names.
     * @return SessionResource|Refusal|RefusalResponse A refusal: `unknownReference` naming `programId` for a
     *                                                 retired program, or the field for a previous session or
     *                                                 an area not on record or retired; `invalidArgument` for
     *                                                 an end left out with no length to take it from;
     *                                                 `areaClash` naming the session that holds the area and
     *                                                 its time; `unknownReference` naming an area or a tool of
     *                                                 `access` not on record, retired or not the caller's to
     *                                                 see, or the choice of a place that is no option of it.
     *                                                 For an instructor: `permissionMissing` naming
     *                                                 `events.session.create` for a field beyond the times and
     *                                                 areas, `invalidArgument` for times past their bounds,
     *                                                 `sessionIncomplete` where the program lacks what
     *                                                 publishing needs, and `overLimit` past the day's number.
     *
     * @throws \LogicException When an instructor's call names no person, which the permission step never lets through.
     */
    public function __invoke(CreateSessionRequest $request, Program|ProgramForAudience $programId): SessionResource|Refusal|RefusalResponse
    {
        $caller = Caller::of($request);
        $record = ProgramForAudience::programOf($programId);
        if ($this->permissions->checkAllRecords($caller, Permission::EventsSessionCreate) !== true) {
            $beyond = $request->beyondInstructorFields();
            if ($beyond !== []) {
                return StandardRefusals::permissionMissing(Permission::EventsSessionCreate);
            }
            $personId = $caller->signedInPersonId();
            $person = $personId === null ? null : $this->people->find($personId->value);
            if ($person === null) {
                throw new \LogicException('events.session.mine.create is for a person: the permission step refuses a call without one.');
            }
            $scheduled = $this->scheduling->schedule($person, $record, $request->times(), $request->allowDoubleBooking(), fn (): bool => $this->permissions->checkAllRecords($caller, Permission::EventsSessionView) === true);

            return $scheduled instanceof Session ? $this->resources->of([$scheduled], $caller)[0] : $scheduled;
        }
        $program = $this->programs->getByKeys([$record->id])[$record->id] ?? null;
        if ($program === null || $program->retired) {
            return SessionRepository::unknown('programId', 'No program in use has that id.');
        }
        $choices = $request->listingChoices();
        $refused = $choices === null ? null : $this->choices->refusal(null, $choices);
        if ($refused !== null) {
            return $refused;
        }
        $from = InputRecords::of($request)->one('fromSessionId', Session::class);
        if ($request->fromSessionId() !== null && $from === null) {
            return ResolveInputIds::unknown('fromSessionId');
        }
        $sent = $request->access();
        $access = $sent === null ? null : $this->places->resolve($caller, $sent, SessionAccessFields::FIELD.'.', null);
        if ($access instanceof Refusal) {
            return $access;
        }
        $session = $this->connections->connection()->transaction(function () use ($request, $program, $choices, $from, $access): Session|Refusal {
            $session = $this->repository->create($program, $request->getDetails(), $from, $request->place(), $request->times(), $request->allowDoubleBooking(), access: $access);
            if ($session instanceof Session && $choices !== null) {
                $this->choices->write($session, $choices);
            } elseif ($session instanceof Session && $from !== null) {
                $this->choices->copy($session, $from);
            }

            return $session;
        });

        return $session instanceof Refusal ? $session : $this->resources->of([$session], $caller)[0];
    }
}
