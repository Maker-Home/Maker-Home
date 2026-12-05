<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiPool;
use App\ApiClient\CalendarEventList;
use App\ApiClient\EventAudience;
use App\ApiClient\EventState;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Support\Admin\Events\EventStates;
use App\Support\Admin\Events\EventWords;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\DatePreset;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of events as it declares itself (docs/design.md ADM-1, W-39, W-54, listEvents,
 * readEventNeighbors), every state asked where its Status is not set, since the list without a state is
 * the calendar's: the search by the event's name, first on its bar; where an event stands, its category and
 * the days it meets, shown from the start; who it is for, its course, its area and whether it needs a
 * teacher, under Add filter. Its days are each a day, as the operation takes them, and the last is included
 * ("To"), or a preset. It has no orders, since the operation takes none. Its report, `managedEventList`,
 * takes its search and its filters by the same names, so its Views menu holds its built-in views, Drafts,
 * Private, Canceled and Needs a teacher, beside the person's own saved views and those others share. It asks
 * the API for a page of the list, and for an event's neighbors in it, with the query as the list's reader
 * kept it, the search included.
 *
 * One more filter, the run (`firstOfRunId`, EVT-15), is set by the event's page alone, by its All events
 * of the run, and is not offered under Add filter ({@see ListFilter::setElsewhere()}); the page says it as
 * "One run" with Remove filter. The contract says only a person who reads every event is shown a run
 * (`x-shownWith`), and the API refuses the filter to anyone else, so it is drawn disabled for them as any
 * such filter is. listEvents and readEventNeighbors take it as they take the others, so an event opened
 * from one run's list is drawn with Previous and Next.
 */
final readonly class EventList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.events.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listEvents';

    /** The filter of one run, by its first event's id, which the event's page sets. */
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
     * The list's declaration, which EventsAdminServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        $states = [];
        foreach (EventState::cases() as $state) {
            $states[$state->value] = EventWords::state($state);
        }
        $audiences = [];
        foreach (EventAudience::cases() as $audience) {
            $audiences[$audience->value] = EventWords::audience($audience);
        }

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            neighbors: self::class,
            report: self::REPORT,
            search: ListFilter::text('search', 'Name'),
            filters: [
                ListFilter::choice('state', 'Status', $states)->shownFromStart(),
                ListFilter::record('categoryId', 'Category', EventCategoryChoices::class)->shownFromStart(),
                ListFilter::days('from', 'until', 'Meets')->throughLastDay()->withPreset('datePreset')->shownFromStart(),
                ListFilter::choice('audience', 'Who it is for', $audiences),
                ListFilter::record('courseId', 'Course', CourseChoices::class),
                ListFilter::record('areaId', 'Area', AreaChoices::class),
                ListFilter::yesOrNo('needsTeacher', 'Needs a teacher'),
                ListFilter::record(self::RUN, 'One run', null, 'readEventNeighbors')->setElsewhere(),
            ],
            views: [
                new BuiltInView('Drafts', ['state' => EventState::Draft->value]),
                new BuiltInView('Private', ['state' => EventState::Private->value]),
                new BuiltInView('Canceled', ['state' => EventState::Canceled->value]),
                new BuiltInView('Needs a teacher', ['needsTeacher' => 'yes']),
            ],
        );
    }

    /**
     * The preset the API is asked for: the address's, or This month where the address sets neither a
     * preset nor a day, so the list opens on this month and not on the oldest event (ADM-1).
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
    public function page(ListQuery $query): CalendarEventList|Refusal
    {
        return $this->pool->listEvents(
            state: EventState::tryFrom($query->get('state') ?? '')->value ?? EventStates::every(),
            audience: EventAudience::tryFrom($query->get('audience') ?? ''),
            from: $query->get('from'),
            until: $query->get('until'),
            datePreset: $this->preset($query)?->value,
            categoryId: $query->get('categoryId'),
            courseId: $query->get('courseId'),
            areaId: $query->get('areaId'),
            firstOfRunId: $query->get(self::RUN),
            needsTeacher: $query->bool('needsTeacher'),
            search: $query->get('search'),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }

    /**
     * Ask for an event's neighbors in the list, with the same filters, and no page.
     *
     * @param  string  $recordId  The event's id.
     * @param  ListQuery  $query  The list's query.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readEventNeighbors(
            $recordId,
            state: EventState::tryFrom($query->get('state') ?? '')->value ?? EventStates::every(),
            audience: EventAudience::tryFrom($query->get('audience') ?? ''),
            from: $query->get('from'),
            until: $query->get('until'),
            datePreset: $this->preset($query)?->value,
            categoryId: $query->get('categoryId'),
            courseId: $query->get('courseId'),
            areaId: $query->get('areaId'),
            firstOfRunId: $query->get(self::RUN),
            needsTeacher: $query->bool('needsTeacher'),
            search: $query->get('search'),
        );
    }
}
