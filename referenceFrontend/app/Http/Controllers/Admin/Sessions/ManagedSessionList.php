<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\ProgramAudience;
use App\ApiClient\Refusal;
use App\ApiClient\SessionList;
use App\ApiClient\SessionRegistration;
use App\ApiClient\SessionState;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\DatePreset;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;
use App\Support\Admin\Sessions\SessionStates;
use App\Support\Admin\Sessions\SessionWords;

/**
 * The list of sessions as it declares itself (docs/design.md ADM-1, W-39, W-54, listSessions,
 * readSessionNeighbors), every state asked where its Status is not set, since the list without a state is
 * the calendar's: the search by the session's name, first on its bar; where a session stands, its category and
 * the days it meets, shown from the start; who it is for, how a person comes (Registration), its program,
 * its area and whether it needs a teacher, under Add filter. Its days are each a day, as the operation takes them, and the last is included
 * ("To"), or a preset. It has no orders, since the operation takes none. Its report, `managedEventList`,
 * takes its search and its filters by the same names, so its Views menu holds its built-in views, Drafts,
 * Private, Canceled and Needs a teacher, beside the person's own saved views and those others share. It asks
 * the API for a page of the list, and for a session's neighbors in it, with the query as the list's reader
 * kept it, the search included.
 *
 * One more filter, the run (`firstOfRunId`, EVT-15), is set by the session's page alone, by its All sessions
 * of the run, and is not offered under Add filter ({@see ListFilter::setElsewhere()}); the page says it as
 * "One run" with Remove filter. The contract says only a person who reads every session is shown a run
 * (`x-shownWith`), and the API refuses the filter to anyone else, so it is drawn disabled for them as any
 * such filter is. listSessions and readSessionNeighbors take it as they take the others, so a session opened
 * from one run's list is drawn with Previous and Next.
 */
final readonly class ManagedSessionList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.sessions.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listSessions';

    /** The filter of one run, by its first session's id, which the session's page sets. */
    public const string RUN = 'firstOfRunId';

    /** The report of this list, which takes its filters by the same names. */
    public const string REPORT = 'managedEventList';

    /**
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a record's neighbors.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which SessionsAdminServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        $states = [];
        foreach (SessionState::cases() as $state) {
            $states[$state->value] = SessionWords::state($state);
        }
        $audiences = [];
        foreach (ProgramAudience::cases() as $audience) {
            $audiences[$audience->value] = SessionWords::audience($audience);
        }
        $registrations = [];
        foreach (SessionRegistration::cases() as $registration) {
            $registrations[$registration->value] = SessionWords::registration($registration);
        }

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            neighbors: self::class,
            report: self::REPORT,
            search: ListFilter::text('search', 'Name'),
            filters: [
                ListFilter::choice('state', 'Status', $states)->shownFromStart(),
                ListFilter::record('categoryId', 'Category', CategoryChoices::class)->shownFromStart(),
                ListFilter::days('from', 'until', 'Meets')->throughLastDay()->withPreset('datePreset')->shownFromStart(),
                ListFilter::choice('audience', 'Who it is for', $audiences),
                ListFilter::choice('registration', 'Registration', $registrations),
                ListFilter::record('programId', 'Program', ProgramChoices::class),
                ListFilter::record('areaId', 'Area', AreaChoices::class),
                ListFilter::yesOrNo('needsTeacher', 'Needs a teacher'),
                ListFilter::record(self::RUN, 'One run', null, 'readSessionNeighbors')->setElsewhere(),
            ],
            views: [
                new BuiltInView('Drafts', ['state' => SessionState::Draft->value]),
                new BuiltInView('Private', ['state' => SessionState::Private->value]),
                new BuiltInView('Canceled', ['state' => SessionState::Canceled->value]),
                new BuiltInView('Needs a teacher', ['needsTeacher' => 'yes']),
            ],
        );
    }

    /**
     * The preset the API is asked for: the address's, or This month where the address sets neither a
     * preset nor a day, so the list opens on this month and not on the oldest session (ADM-1).
     *
     * @param  ListQuery  $query  The list's query.
     * @return ?DatePreset Null where the address sets a day.
     */
    public function preset(ListQuery $query): ?DatePreset
    {
        $preset = $query->preset('datePreset');
        $unset = $query->get('from') === null && $query->get('until') === null;

        return $preset ?? ($unset ? DatePreset::of('thisMonth') : null);
    }

    /**
     * A page of the list: of this month where the address sets neither a preset nor a day.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): SessionList|Refusal
    {
        return $this->pool->listSessions(
            state: SessionState::tryFrom($query->get('state') ?? '')->value ?? SessionStates::every(),
            audience: ProgramAudience::tryFrom($query->get('audience') ?? ''),
            registration: SessionRegistration::tryFrom($query->get('registration') ?? ''),
            from: $query->get('from'),
            until: $query->get('until'),
            datePreset: $this->preset($query)?->value,
            categoryId: $query->get('categoryId'),
            programId: $query->get('programId'),
            areaId: $query->get('areaId'),
            firstOfRunId: $query->get(self::RUN),
            needsTeacher: $query->bool('needsTeacher'),
            search: $query->get('search'),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }

    /**
     * Ask for a session's neighbors in the list, with the same filters, and no page.
     *
     * @param  string  $recordId  The session's id.
     * @param  ListQuery  $query  The list's query.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readSessionNeighbors(
            $recordId,
            state: SessionState::tryFrom($query->get('state') ?? '')->value ?? SessionStates::every(),
            audience: ProgramAudience::tryFrom($query->get('audience') ?? ''),
            registration: SessionRegistration::tryFrom($query->get('registration') ?? ''),
            from: $query->get('from'),
            until: $query->get('until'),
            datePreset: $this->preset($query)?->value,
            categoryId: $query->get('categoryId'),
            programId: $query->get('programId'),
            areaId: $query->get('areaId'),
            firstOfRunId: $query->get(self::RUN),
            needsTeacher: $query->bool('needsTeacher'),
            search: $query->get('search'),
        );
    }
}
