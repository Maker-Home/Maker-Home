<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Sessions;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Sessions\ChangeSessionRequest;
use App\Http\Requests\Sessions\SessionAccessFields;
use App\Http\Resources\Calendar\Session as SessionResource;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\People\PersonViews;
use App\Services\SessionListings\SessionListingChoices;
use App\Services\Sessions\SessionAccessPlaces;
use App\Services\Sessions\SessionRanges;
use App\Services\Sessions\SessionReadResources;
use App\Services\Sessions\SessionRepository;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Sessions\SessionAccess;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Change a session (docs/design.md EVT-1, EVT-5, EVT-8, EVT-11, EVT-12, EVT-25, EVT-28, EVT-29): its facts, its
 * start, its end, the areas it books and its place, by whoever manages sessions; and its note alone, by an
 * instructor of the session, a session's host among them, while their powers over it last. Only what is sent
 * changes. A published session given another
 * start, end, area or place keeps the move with its reason, which its registrants are told, and a session
 * that holds attendance keeps its start and its end. A published session is
 * never made private, and a canceled one changes no more. A draft given a program, or another program, is
 * refused while anyone named on it is not on that program's list of instructors (CERT-11); the refusal
 * names them only where the caller may see each of their names (SEC-10). A change to a published session
 * announces `session.changed` with the fields that changed. Where it is posted is sent whole and replaces
 * every choice before (EVT-13, EVT-38). With a range, the facts sent are given to this and following sessions
 * or all sessions of its run as one (EVT-15), each changed as one session is, its times and areas moved by its
 * own distance in days from this one, those that have started, are canceled or hold attendance left as
 * they are; where a run is posted is set on its first session alone.
 *
 * What its registrations open (EVT-34, EVT-39, D122, D285), where sent, replaces each session's whole, as a
 * program's does: the areas whose readers it opens and the tools, the window around the session, whether an
 * outside door waits for an instructor and the doors kept unlocked. Each area and tool is one the caller may
 * see, or one already on the session the path names and sent as it stands there; another is refused exactly as one that does not exist is refused the caller, before anything is written. It follows the range as
 * the other facts do, but for a place the caller may not see, which stays on each session as that session holds it, and its change is written apart from theirs, so it is a line of the audit trail of its
 * own. It announces nothing. It stores what was set and decides nothing: whether a reader lets a person in is
 * the access decision's. The facts and the access are one change: a refusal of either changes neither.
 *
 * It answers the session as reading it gives it to the caller.
 */
final readonly class ChangeSession
{
    /** The one field an instructor of the session writes. */
    private const string NOTE = 'note';

    /**
     * @param  SessionRanges  $ranges  The session, or the range of its run, changed.
     * @param  SessionRepository  $repository  What the session's registrations open now, whose places the caller may not see a save keeps as they stand.
     * @param  SessionAccessPlaces  $places  Finds each place its registrations open and asks whether the caller reaches it.
     * @param  SessionReadResources  $resources  The answer, as reading the session gives it to the caller.
     * @param  PersonViews  $views  Whether the caller reaches a person a refusal would name.
     * @param  SessionListingChoices  $choices  Where it is posted.
     * @param  ConnectionResolverInterface  $connections  The transaction its facts and its choices are written in. Its default connection is asked at each call.
     * @param  Authorizer  $permissions  Whether the caller manages sessions, or writes the note alone as an instructor of this one.
     */
    public function __construct(
        private SessionRanges $ranges,
        private SessionRepository $repository,
        private SessionAccessPlaces $places,
        private SessionReadResources $resources,
        private PersonViews $views,
        private SessionListingChoices $choices,
        private ConnectionResolverInterface $connections,
        private Authorizer $permissions,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeSessionRequest  $request  What changes.
     * @param  Session  $sessionId  The session the path names.
     * @return SessionResource|Refusal A refusal: `permissionMissing` naming `events.session.edit` for an
     *                                 instructor who sends anything but the note; `sessionCanceled`;
     *                                 `privateNotPublished` naming `audience`;
     *                                 `unknownReference`, `currencyRefused`, `ageBandUnknown` or `invalidArgument`
     *                                 naming the fact at fault; `unknownReference` naming the field of an
     *                                 area or a tool of `access` not on record, retired, or not the caller's
     *                                 to see; `invalidArgument` naming a door's time longer than the setting
     *                                 allows; `notProgramInstructor` naming `programId`;
     *                                 `invalidArgument` naming `listingChoices` for a repeat, and
     *                                 `unknownReference` naming the choice of a place that is no option of it;
     *                                 `invalidArgument` naming `range` for a session of no run, or a range of more
     *                                 than 400 sessions; `sessionEnded` for times given to a session that is over;
     *                                 `invalidArgument` naming `reason` for a published session moved with none;
     *                                 `attendanceTaken` for a session that holds attendance given another start or
     *                                 end; `areaClash`, unless a double booking is allowed.
     */
    public function __invoke(ChangeSessionRequest $request, Session $sessionId): SessionResource|Refusal
    {
        $caller = Caller::of($request);
        $beyond = $this->beyondTheNote($request, $caller, $sessionId);
        if ($beyond !== null) {
            return $beyond;
        }
        $choices = $request->listingChoices();
        $sent = $request->access();
        $access = $sent === null ? null : $this->places->resolve($caller, $sent, SessionAccessFields::FIELD.'.', $this->repository->accessOf([$sessionId])[$sessionId->id]);
        if ($access instanceof Refusal) {
            return $access;
        }
        $session = $this->connections->connection()->transaction(function () use ($request, $sessionId, $caller, $choices, $access): Session|Refusal {
            $locked = $choices === null ? null : $this->choices->locked($sessionId);
            if ($locked !== null) {
                $refused = $this->choices->refusal($locked, $choices);
                if ($refused !== null) {
                    return $refused;
                }
            }
            $keep = $access === null ? null : fn (SessionAccess $own, SessionAccess $resolved): SessionAccess|Refusal => $this->places->keep($caller, $resolved, $own, SessionAccessFields::FIELD.'.');
            $session = $this->ranges->change($sessionId, $request->range(), $request->getDetails(), fn (Person $person): bool => $this->views->mayAddress($person, $caller), $access, $keep, $request->schedule(), $request->allowDoubleBooking());
            if ($session instanceof Session && $locked !== null) {
                $this->choices->write($locked, $choices);
            }

            return $session;
        });

        return $session instanceof Refusal ? $session : $this->resources->of([$session], $caller)[0];
    }

    /**
     * The refusal of a caller who reached the session as its instructor and sent more than its note: only
     * whoever manages sessions changes anything else of it (EVT-11). Null for one who manages sessions, and
     * for an instructor who sends the note alone.
     *
     * @param  ChangeSessionRequest  $request  What changes.
     * @param  Caller  $caller  Who calls.
     * @param  Session  $session  The session the path names.
     */
    private function beyondTheNote(ChangeSessionRequest $request, Caller $caller, Session $session): ?Refusal
    {
        if ($this->permissions->checkRecord($caller, Permission::EventsSessionEdit, $session) === true) {
            return null;
        }

        return array_diff(array_keys($request->json()->all()), [self::NOTE]) === [] ? null : StandardRefusals::permissionMissing(Permission::EventsSessionEdit);
    }
}
