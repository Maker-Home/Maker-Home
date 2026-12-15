<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiPool;
use App\ApiClient\CalendarEvent;
use App\ApiClient\Course;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Courses\CourseTaxClasses;
use App\Http\Controllers\Admin\Events\Listings\ListingChoices;
use App\Http\Controllers\Admin\Store\ListedItemsChoice;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Events\EventChoices;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Events\WhoCanComeForm;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\Steps;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/events/new`: the page that makes an event (createEvent, docs/design.md W-39 steps 1 and 2,
 * W-54, D317), drawn by the event's own view with no event (admin/events/show.blade.php), under the record
 * head with Back alone, its button (Create, or Book the area) that can be pressed from the start, and
 * neither More nor Discard. Its sections are the event's own, from the same field views: Details (a class of
 * a course or a general event, its title, text and categories as boxes that can each be ticked, whether it
 * is a private use of an area, a note, and beside them its picture), Date and place (its start and end with
 * how it repeats under them, and its place), Who can attend, Registration and prices with a general event's
 * Store items, Access, Links and posting, and People with who teaches it, a line of pills searched from the
 * roll, or for a class among its course's instructors (EVT-11), following the course chosen in Details. Instructor pay, Which events and the other cards of People are not drawn, since they are of an event
 * that exists. Access starts as a class's course's, or as the event it starts from has it, and is sent only
 * where it is changed; the Store items start as the event it starts from lists them. Who can attend starts as that event has it, or, on a new general event, everyone, with each of the organization's age bands on its own. Links and instructors
 * start empty. Without the permission to make an event every field and the button are drawn disabled with
 * the kit's sentence; the links without the permission to set them, and the instructors without the
 * permissions to set them and to search the roll, or the course's instructors for a class.
 *
 * Picking a course fills nothing here: a class's prices, materials fee, duration and seats are its
 * course's, and none is sent for it. `?course=` is Schedule a class, from a course's page or a list of
 * class demand: the course is drawn as words, its prices and seats read only, as readCourse answers them,
 * and Back leads to the course; so are those of the course of a class started from. `?from=` is Duplicate:
 * the page names the event it starts from, which the server fills what is left empty from (decision 24 of
 * the events plan), chooses nothing for the person, and Back leads to that event. `?hold=1` is Book an area:
 * private and an area are chosen, for a private use of an area that holds it and that only admins see
 * (decision 25), and it is posted nowhere. New event and Book an area lead back to the list. The areas,
 * categories and courses offered are those the API answers now; where it is posted when it is published,
 * {@see ListingChoices}. The form carries an idempotency key, so a second press makes no second event, and a
 * second key for the repeat its Repeat may ask ({@see CreateEvent::REPEAT_KEY}), new at each drawing since no
 * repeat was sent before the event was made.
 *
 * A general event's page also asks the tax class of its seat and of its materials fee as its page does once
 * made ({@see EventTaxClasses::choices()}): each at the class of its type, or, on Duplicate, as the event
 * started from has it where the person may set them. A class's draws its course's two classes read only
 * instead, and asks none.
 */
final readonly class ShowNewEvent
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  EventChoices  $choices  The areas, categories and courses to choose from.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  RefusalsForPeople  $refusals  Makes a refusal of the course fit to show.
     * @param  Factory  $views  Blade.
     * @param  ListingChoices  $listings  Where the event is posted when it is published.
     * @param  CourseTaxClasses  $courseTaxClasses  The tax classes of a class's course, drawn read only.
     * @param  EventTaxClasses  $taxClasses  The tax classes a general event's lines are offered.
     * @param  CurrentPerson  $access  Whether the person may make an event.
     * @param  UrlGenerator  $urls  Where Back leads.
     * @param  EventAccessChoices  $accessChoices  The areas and tools a registration may open.
     * @param  ListedItemsChoice  $items  The Store items a general event may list.
     * @param  OrganizationTime  $organization  The organization's age bands, which a new general event's Who can attend draws.
     */
    public function __construct(
        private ApiPool $pool,
        private EventChoices $choices,
        private AdminResponses $responses,
        private IdempotencyKeys $keys,
        private RefusalsForPeople $refusals,
        private Factory $views,
        private ListingChoices $listings,
        private CourseTaxClasses $courseTaxClasses,
        private EventTaxClasses $taxClasses,
        private CurrentPerson $access,
        private UrlGenerator $urls,
        private EventAccessChoices $accessChoices,
        private ListedItemsChoice $items,
        private OrganizationTime $organization,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with `from`, `hold` or `course` in its query.
     */
    public function __invoke(Request $request): Response
    {
        $fromId = FormInput::query($request, 'from');
        $from = null;
        if ($fromId !== null) {
            $unopened = $this->responses->unlessRoleGrants('readEventNeighbors', 'New event');
            if ($unopened !== null) {
                return $unopened;
            }
        }
        // Who is calling, alone; then the event it starts from and what the form offers, together with the organization.
        $this->access->token();
        $askedFrom = $fromId === null ? null : $this->pool->readEvent($fromId);
        $hold = $fromId === null && FormInput::query($request, 'hold') === '1';
        $askedListings = $hold ? null : $this->listings->askForNew();
        $areas = $this->pool->listEventAreas(limit: EventChoices::MOST);
        $categories = $this->pool->listEventCategories(limit: EventChoices::MOST);
        $courses = $this->pool->listCourses(limit: EventChoices::MOST);
        $accessAreas = $this->accessChoices->askAreas($this->pool);
        $accessTools = $this->accessChoices->askTools($this->pool);
        $askedItems = $this->items->askFirstPage($this->pool);
        if ($askedFrom !== null) {
            $from = $askedFrom->answer();
            if ($from instanceof Refusal) {
                return $this->responses->refusedPage($from, 'readEvent', 'New event');
            }
        }
        $course = $from === null ? FormInput::query($request, 'course') : null;
        $classCourse = $this->classCourse($from?->course->id ?? $course);
        // What it starts with where nothing is typed: a class its course's access, a duplicate the access and the Store items of the event it starts from.
        $access = $classCourse instanceof Course && $from === null ? $classCourse->access : $from?->access;
        $general = $classCourse === null;
        // A class's instructors are chosen among its course's (EVT-11); a general event's from the roll.
        $classCourseId = $classCourse === null ? null : ($from?->course->id ?? $course);

        return new Response($this->views->make('admin.events.show', [
            'event' => null,
            'steps' => $this->steps($from, $classCourse, $course),
            'saveWhyOff' => $this->access->mayCall('createEvent') ? null : NoPermission::WORDS,
            'timesOpen' => true,
            'timesSaved' => false,
            'from' => $from,
            'course' => $course,
            'classCourse' => $classCourse,
            'classTaxClasses' => $this->courseTaxClasses->forClass($classCourse),
            'taxChoices' => $classCourse === null ? $this->taxClasses->choices() : null,
            'listingChoices' => $hold ? null : $this->listings->forNew($from, $classCourse !== null, $askedListings),
            'hold' => $hold,
            'areas' => $this->choices->areasOf($areas->answer()),
            'categories' => $this->choices->categoriesOf($categories->answer()),
            'courses' => $this->choices->coursesOf($courses->answer()),
            'idempotencyKey' => $this->keys->forForm($request, CreateEvent::FORM),
            'repeatKey' => $this->keys->forForm($request, CreateEvent::REPEAT_KEY),
            'newAccess' => $access,
            'accessChoices' => $this->accessChoices->aroundAnswered($access, $classCourse instanceof Course ? $classCourse->lengthSeconds : null, $accessAreas?->answer(), $accessTools?->answer()),
            'links' => EventLinksInput::drawnNew($request),
            'linksWhyOff' => $this->access->mayCall('setEventLinks') ? null : NoPermission::WORDS,
            'itemRows' => $general ? $this->items->chosenAnswered($from === null ? [] : $from->itemIds ?? [], $askedItems?->answer()) : null,
            'itemsListed' => ListedItemsChoice::listed($from?->itemIds),
            'itemsWhyOff' => $this->items->mayChoose() ? null : NoPermission::WORDS,
            'newWhoCanCome' => $general ? ($from === null ? WhoCanComeForm::newGroup($this->organization->organization()->ageBands ?? [0]) : $from->whoCanCome) : null,
            'instructorsCourse' => $classCourseId,
            'courseInstructorsWhyOff' => $this->access->mayCall('setEventInstructors') && $this->access->mayCall('listCourseInstructors') ? null : NoPermission::WORDS,
            'instructorsWhyOff' => $this->access->mayCall('setEventInstructors') && $this->access->mayCall($classCourseId === null ? 'listPeople' : 'listCourseInstructors') ? null : NoPermission::WORDS,
        ])->render());
    }

    /**
     * Back alone: to the event Duplicate starts from, by its title; to the course Schedule a class is for, by
     * its name; to the list of events otherwise.
     *
     * @param  ?CalendarEvent  $from  The event it starts from, as readEvent answered it.
     * @param  Course|ShownRefusal|null  $classCourse  The course of the class scheduled, as readCourse answered it.
     * @param  ?string  $course  The id of the course Schedule a class is for.
     */
    private function steps(?CalendarEvent $from, Course|ShownRefusal|null $classCourse, ?string $course): Steps
    {
        return match (true) {
            $from !== null => Steps::backAlone($this->urls->route('admin.events.show', ['eventId' => $from->id]), $from->title),
            $course !== null && $course !== '' => Steps::backAlone($this->urls->route('admin.courses.show', ['courseId' => $course]), $classCourse instanceof Course ? $classCourse->name : 'the course'),
            default => Steps::backAlone($this->urls->route(EventList::ROUTE), 'Events'),
        };
    }

    /**
     * The course of the class scheduled or started from, whose prices and seats the form draws read only.
     *
     * @param  ?string  $courseId  The course's id; null where the form is for no class yet.
     */
    private function classCourse(?string $courseId): Course|ShownRefusal|null
    {
        if ($courseId === null || $courseId === '') {
            return null;
        }
        $course = $this->pool->readCourse($courseId)->answer();

        return $course instanceof Refusal ? $this->refusals->forPerson($course, 'readCourse') : $course;
    }
}
