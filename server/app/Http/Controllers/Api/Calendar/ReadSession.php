<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Calendar;

use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Calendar\ReadSessionRequest;
use App\Http\Resources\Calendar\Session as SessionResource;
use App\Models\Sessions\Session;
use App\Services\Includes\IncludeReader;
use App\Services\Permissions\RecordPermissions;
use App\Services\Sessions\ProgramAudiences;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionReadResources;
use App\Services\Sessions\SessionResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Read one session's page (docs/design.md EVT-2, EVT-12, EVT-16, R402, ADM-1, API-25): the session as the
 * calendar answers it. A draft and a private session are refused, naming the permission to read every session, to
 * every caller but one who reads every session and a person named to teach it, who reads it to see why they
 * take no attendance at it (`teachingClosedReason`, EVT-11); an id that names no session is not found. A session for members is answered to a caller outside its audience in the short form, its id,
 * title, audience, start and end, with the words that say who it is for, since its being there is no secret;
 * nothing else of it is given. A whole answer names the people who teach it, to everyone, and no other
 * person. A whole answer gives the session's terms, and to a signed-in caller what the session is to them:
 * registered, free to register, or what is missing, in the words registering would refuse with, and
 * whether they may take its attendance.
 *
 * A caller who reads every session, an admin who runs events by a role whose powers are live, their personal
 * token, or a key given the permission, reads any session whole, a draft and a private one included, with
 * the facts that manage it: its state, whether it is private, its online link, its length, when it was
 * recorded, made and published, its run, what its registrations open, whether its waiting list follows the
 * organization's, its instructors not certified to teach it, whether they may take its attendance, where it
 * is posted, and, to one who sees money or reads the tax table, how its instructors are paid and which of
 * its lines are set apart in a tax class. No other caller is given any of these, an online link included.
 *
 * A caller names in `include` what to give beside it (API-25, R577, R579): who is registered for it, the first
 * page of its roster with each person's check-in, which listSessionRegistrations goes on from; the instructors'
 * time entries; its walk-in codes; and its signature requests, each the first page of its own list. The answer
 * then carries `included`, `includable` and `includeWaiting`. An include the caller may not be given is left out,
 * and the call is never refused for it. To a person signed in, `yours` also gives their own reimbursement requests
 * on the session (PAY-78), so a teaching card reads the class in this one call (POR-12).
 *
 * The read is public, so every call of it, an instructor's load of their card among them, is counted in its class
 * against the caller's address, whoever is signed in, and the includes add nothing to the count (SEC-48).
 */
final readonly class ReadSession
{
    /**
     * @param  SessionResources  $resources  The answer.
     * @param  ProgramAudiences  $audiences  Whether the caller is a member, and whether they read every session, each asked once, and the stamp of a use where a draft or a private session is given.
     * @param  PersonRepository  $people  The person signed in.
     * @param  IncludeReader  $includes  Gives the includes named.
     * @param  SessionInstructors  $instructors  Whether the person signed in is named to teach a draft or a private session.
     * @param  SessionReadResources  $reads  What the session is to the person beyond the calendar's answer: their own reimbursement requests on it.
     */
    public function __construct(
        private SessionResources $resources,
        private ProgramAudiences $audiences,
        private PersonRepository $people,
        private IncludeReader $includes,
        private SessionInstructors $instructors,
        private SessionReadResources $reads,
    ) {}

    /**
     * The session.
     *
     * @param  ReadSessionRequest  $request  The includes named, and the caller.
     * @param  Session  $sessionId  The session the path names.
     * @return SessionResource|Refusal A refusal with code `permissionMissing` naming `events.session.view` for a draft or a
     *                                 private session, to a caller who does not read every session and is not named to teach it.
     */
    public function __invoke(ReadSessionRequest $request, Session $sessionId): SessionResource|Refusal
    {
        $caller = Caller::of($request);
        $everySession = $this->audiences->readsEverySession($caller);
        $personId = $caller->signedInPersonId();
        $person = $personId === null ? null : $this->people->find($personId->value);
        $hidden = $sessionId->published_at === null || $sessionId->private;
        if (! $everySession && $hidden && ($person === null || ! $this->instructors->isNamedOn($person->id, $sessionId->id))) {
            return RecordPermissions::notPermitted($request, Permission::EventsSessionView);
        }
        if ($everySession) {
            $this->audiences->stampWhereHidden($caller, [$sessionId]);
        }
        $viewer = $this->audiences->viewerOf($caller);

        $session = $this->reads->withYours($this->resources->calendar([$sessionId], $viewer, $person, byId: true, asking: $caller, everySession: $everySession, withOthers: true), [$sessionId], $caller, $person)[0];

        return $request->sentInclude() ? $session->withIncluded($this->includes->read($caller, $sessionId, $sessionId->publicId(), $request->includes())) : $session;
    }
}
