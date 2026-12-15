<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Sessions;

use App\Http\Middleware\ResolveInputIds;
use App\Http\Requests\Sessions\SetSessionInstructorsRequest;
use App\Http\Resources\Calendar\Session as SessionResource;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\People\PersonViews;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRanges;
use App\Services\Sessions\SessionReadResources;
use App\Support\Api\Caller;
use App\Support\Api\InputRecords;
use App\Support\Refusal;

/**
 * Set who teaches a session (docs/design.md EVT-11, PRM-15), called by the Instructors card of a session's
 * admin page when an admin who manages events adds or removes a person: every instructor of a session of a class,
 * or host of a session of an event, eight at most, sent whole, replacing those it had. A session of a class
 * takes its instructors from its program's list: a person named newly who is not on it is refused, and one named already stays
 * without being asked again. Any person on record can host a session of an event. A person the caller
 * may not see is answered as one not on record, unless they teach the session already (SEC-10). Being an
 * instructor of a session lets that person take its attendance, and reach nothing of another
 * session; a person taken off it reaches it no more at once. A session's page names its instructors to everyone
 * who may read it. Each change is in the audit trail. With a range, the list is set on this and following
 * sessions or all sessions of its run as one (EVT-15), replacing each one's, those that have started, are
 * canceled or hold attendance left as they are; one refusal for any of them sets none.
 *
 * It answers the session as reading it gives it to the caller.
 */
final readonly class SetSessionInstructors
{
    /**
     * @param  SessionInstructors  $instructors  Who teaches each session.
     * @param  SessionRanges  $ranges  The session, or the range of its run, set.
     * @param  SessionReadResources  $resources  The answer, as reading the session gives it to the caller.
     * @param  PersonViews  $views  Whether the caller may see each person named.
     */
    public function __construct(
        private SessionInstructors $instructors,
        private SessionReadResources $resources,
        private PersonViews $views,
        private SessionRanges $ranges,
    ) {}

    /**
     * Set them.
     *
     * @param  SetSessionInstructorsRequest  $request  Who teaches it, whole, and which sessions.
     * @param  Session  $sessionId  The session the path names.
     * @return SessionResource|Refusal A refusal: `unknownReference` naming the field of a person not on
     *                                 record, or one the caller may not see who does not teach it already;
     *                                 `notProgramInstructor` naming the field of each person named newly
     *                                 on a class who is not on any of the events' programs' lists;
     *                                 `sessionCanceled`; `invalidArgument` naming `range` for an event of no run, or a
     *                                 range of more than 400 events.
     */
    public function __invoke(SetSessionInstructorsRequest $request, Session $sessionId): SessionResource|Refusal
    {
        $caller = Caller::of($request);
        $people = [];
        $teaching = null;
        foreach (array_keys($request->personIds()) as $index) {
            $person = InputRecords::of($request)->one("personIds.{$index}", Person::class);
            // A person the caller may not see is answered as nobody, unless they teach it already, so the
            // list can be sent back whole (SEC-10).
            if ($person instanceof Person && ! $this->views->mayAddress($person, $caller)) {
                $teaching ??= array_map(static fn (Person $teacher): int => $teacher->id, $this->instructors->of([$sessionId])[$sessionId->id] ?? []);
                $person = in_array($person->id, $teaching, true) ? $person : null;
            }
            if (! $person instanceof Person) {
                return ResolveInputIds::unknown("personIds.{$index}");
            }
            $people[] = $person;
        }
        $set = $this->ranges->setInstructors($sessionId, $request->range(), $people);

        return $set instanceof Refusal ? $set : $this->resources->of([$set], $caller)[0];
    }
}
