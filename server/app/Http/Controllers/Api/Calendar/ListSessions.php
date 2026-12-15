<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Calendar;

use App\Contracts\Authorizer;
use App\Contracts\People\PersonRepository;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Contracts\Sessions\RegistrationDetails;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Calendar\ListSessionsRequest;
use App\Http\Resources\Calendar\SessionList;
use App\Services\Lists\DayRanges;
use App\Services\RateLimits\AfterTransactions;
use App\Services\Sessions\Practice\PracticeSessions;
use App\Services\Sessions\ProgramAudiences;
use App\Services\Sessions\SessionLists;
use App\Services\Sessions\SessionResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List sessions (docs/design.md EVT-2, EVT-16, EVT-28, EVT-29, ADM-1, API-25). Without a state it is the
 * calendar: the published sessions that are not private, canceled ones included and marked until they are
 * over. A state, or several, keeps the sessions in one of them; drafts and private sessions are listed only to
 * a caller who reads every session, and any other caller gets only the published and canceled sessions they
 * could read. A span of days, days where the organization is, keeps the sessions that start on one of
 * them, at most 92 days where both ends are sent to a caller who does not read every session, and
 * either end may be left out for a span open on that side. Each session is listed once, in the order of its start, then by its id. The list is searched by
 * the session's name, every word found in it, case ignored, and filtered by state, audience, category, type, program, area, who teaches them, whether they are free and how a person
 * comes, and, where asked, only those not yet over by the server's clock. Anyone may read it, and any site
 * may. Sessions for members are listed whole for a member, and for anyone else in the short form, its id,
 * title, audience, start, end and a session's program alone; a filter on what the short form does not give
 * leaves them out for that caller, and the filter by program keeps them, since anyone reads a program
 * (R402, API-5, EVT-17). Each whole answer gives both prices and says which the caller would pay; none
 * names a person but those who teach it. Each gives the session's terms in force: when registration closes, until
 * when a cancel gives back everything, and the share after that. To a signed-in caller each also says what
 * the session is to them, as registering would answer it: registered, with where it stands; free to register;
 * or what is missing, in the words registering would refuse with, and whether they may take its
 * attendance. Where asked, the list holds only the sessions the caller is registered for.
 *
 * Filtered to the caller as the instructor, on a span that holds today, the first page also holds the caller's
 * practice session, in its place by its start, and the total counts it, for a person to whom teaching is offered
 * (EVT-48); no other list holds it.
 *
 * A caller who reads every session, an admin who runs events by a role whose powers are live, their personal
 * token, or a key given the permission, is listed every session whole whatever its audience, with the facts
 * that manage it as the read gives them, where it is posted aside: its state, whether it is private, its
 * online link and the rest. No other caller is given any of these, an online link included, and the filter
 * by run, which reads the session's run that only such a caller is shown, is refused to any other.
 */
final readonly class ListSessions
{
    /**
     * @param  SessionLists  $lists  The calendar.
     * @param  SessionResources  $resources  The answer for each.
     * @param  ProgramAudiences  $audiences  Whether the caller is a member, and whether they read every session, each asked once, and the stamp of a use where a draft or a private session is given.
     * @param  PersonRepository  $people  The person signed in.
     * @param  RegistrationDetails  $registrations  The sessions the caller is registered for, for the filter of their own.
     * @param  DayRanges  $ranges  Resolves a preset of days.
     * @param  Authorizer  $permissions  Whether the caller reads every session, as the filter by run asks.
     * @param  RefusedPermissions  $refusals  Counts a refused filter as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     * @param  PracticeSessions  $practice  The practice session's row, where it is listed.
     */
    public function __construct(
        private SessionLists $lists,
        private SessionResources $resources,
        private ProgramAudiences $audiences,
        private PersonRepository $people,
        private RegistrationDetails $registrations,
        private DayRanges $ranges,
        private Authorizer $permissions,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
        private PracticeSessions $practice,
    ) {}

    /**
     * One page of it.
     *
     * @param  ListSessionsRequest  $request  The span, the states, the filters and the page.
     * @return SessionList|Refusal A refusal: `permissionMissing` for the filter by run from a caller
     *                             who does not read every session, which shows a session's run;
     *                             `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListSessionsRequest $request): SessionList|Refusal
    {
        $caller = Caller::of($request);
        $filter = $request->filter($this->ranges);
        if ($filter->firstOfRunId !== null) {
            $held = $this->permissions->checkAllRecords($caller, Permission::EventsSessionView);
            if ($held !== true) {
                $this->after->run(function () use ($caller): void {
                    $this->refusals->countPermissionRefusal($caller->logName());
                });

                return $held;
            }
        }
        $viewer = $this->audiences->viewerOf($caller);
        $everySession = $this->audiences->readsEverySession($caller);
        $personId = $caller->signedInPersonId();
        $person = $personId === null ? null : $this->people->find($personId->value);
        $own = $filter->mine && $person !== null ? $this->registrations->listRegisteredSessionKeys($person) : [];
        $page = $this->lists->calendar($filter, $viewer->isMember(), $request->page(), $own, $everySession);
        if ($page instanceof Refusal) {
            return $page;
        }
        if ($everySession) {
            $this->audiences->stampWhereHidden($caller, $page->items);
        }

        $listed = new SessionList($this->resources->calendar($page->items, $viewer, $person, asking: $caller, everySession: $everySession, withItems: $filter->mine), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);

        return $this->practice->withRow($caller, $filter, $listed);
    }
}
