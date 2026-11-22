<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarEventList;
use App\ApiClient\EventAudience;
use App\ApiClient\EventState;
use App\ApiClient\ListNeighbors;
use App\ApiClient\ManagedEvent;
use App\ApiClient\Refusal;
use App\Support\Admin\Events\EventStates;
use App\Support\Admin\Events\EventWords;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of events as it declares itself (docs/design.md ADM-1, W-39, W-54, listEvents,
 * readEventNeighbors), every state asked where its Status is not set, since the list without a state is
 * the calendar's: where an event stands, its category and the days it meets, shown from the
 * start; who it is for, its course, its area and whether it needs a teacher, under Add filter. Its days
 * are each a day, as the operation takes them, and the last is included ("To"), or a preset. It has no search and
 * no orders, since the operation takes neither. Its report, `managedEventList`, takes its filters by the
 * same names, so its Views menu holds its built-in views, Drafts, Private, Canceled and Needs a teacher,
 * beside the person's own saved views and those others share, and Export runs it. The contract names no
 * permission on any filter. It asks the API for a page of the list, and for an
 * event's neighbors in it, with the query as the list's reader kept it.
 *
 * One more filter, the run (`firstOfRunId`, EVT-15), is set by the event's page alone, by its All events
 * of the run, and is not offered under Add filter ({@see ListFilter::setElsewhere()}); the page says it as
 * "One run" with Remove filter. listEvents does not take it, so a page of one run is asked of
 * listManagedEvents, the admin's list of the same events that does, with the same filters, and each
 * event is drawn as the calendar answers it there. readEventNeighbors does not take it either, so an event
 * opened from one run's list is drawn with Back alone.
 */
final readonly class EventList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.events.index';

    /** The filter of one run, by its first event's id, which the event's page sets. */
    public const string RUN = 'firstOfRunId';

    /** The report of this list, which takes its filters by the same names. */
    public const string REPORT = 'managedEventList';

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(
        private ApiClient $api,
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
            operation: 'listEvents',
            neighbors: self::class,
            report: self::REPORT,
            filters: [
                ListFilter::choice('state', 'Status', $states)->shownFromStart(),
                ListFilter::record('categoryId', 'Category', EventCategoryChoices::class)->shownFromStart(),
                ListFilter::days('from', 'until', 'Meets')->throughLastDay()->withPreset('datePreset')->shownFromStart(),
                ListFilter::choice('audience', 'Who it is for', $audiences),
                ListFilter::record('courseId', 'Course', CourseChoices::class),
                ListFilter::record('areaId', 'Area', AreaChoices::class),
                ListFilter::yesOrNo('needsTeacher', 'Needs a teacher'),
                ListFilter::record(self::RUN, 'One run', null)->setElsewhere(),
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
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): CalendarEventList|Refusal
    {
        $run = $query->get(self::RUN);
        if ($run !== null) {
            $managed = $this->api->listManagedEvents(
                state: EventState::tryFrom($query->get('state') ?? ''),
                audience: EventAudience::tryFrom($query->get('audience') ?? ''),
                from: $query->get('from'),
                until: $query->get('until'),
                datePreset: $query->preset('datePreset'),
                categoryId: $query->get('categoryId'),
                courseId: $query->get('courseId'),
                areaId: $query->get('areaId'),
                needsTeacher: $query->bool('needsTeacher'),
                firstOfRunId: $run,
                cursor: $query->get(ListDeclaration::CURSOR),
            );

            return $managed instanceof Refusal ? $managed : new CalendarEventList(array_map(static fn (ManagedEvent $event): CalendarEvent => $event->event, $managed->items), $managed->nextCursor);
        }

        return $this->api->listEvents(
            state: EventState::tryFrom($query->get('state') ?? '')->value ?? EventStates::every(),
            audience: EventAudience::tryFrom($query->get('audience') ?? ''),
            from: $query->get('from'),
            until: $query->get('until'),
            datePreset: $query->preset('datePreset'),
            categoryId: $query->get('categoryId'),
            courseId: $query->get('courseId'),
            areaId: $query->get('areaId'),
            needsTeacher: $query->bool('needsTeacher'),
            cursor: $query->get(ListDeclaration::CURSOR),
        );
    }

    /**
     * An event's neighbors in the list, with the same filters, and no page; null for one run's list,
     * which the read does not take.
     *
     * @param  string  $recordId  The event's id.
     * @param  ListQuery  $query  The list's query.
     */
    #[\Override]
    public function neighbors(string $recordId, ListQuery $query): ListNeighbors|Refusal|null
    {
        if ($query->get(self::RUN) !== null) {
            return null;
        }

        return $this->api->readEventNeighbors(
            $recordId,
            state: EventState::tryFrom($query->get('state') ?? '')->value ?? EventStates::every(),
            audience: EventAudience::tryFrom($query->get('audience') ?? ''),
            from: $query->get('from'),
            until: $query->get('until'),
            datePreset: $query->preset('datePreset'),
            categoryId: $query->get('categoryId'),
            courseId: $query->get('courseId'),
            areaId: $query->get('areaId'),
            needsTeacher: $query->bool('needsTeacher'),
        );
    }
}
