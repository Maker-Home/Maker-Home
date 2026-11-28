<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\AccessAreaList;
use App\ApiClient\ApiPool;
use App\ApiClient\AreaSummary;
use App\ApiClient\AreaSummaryList;
use App\ApiClient\CalendarEvent;
use App\ApiClient\Course;
use App\ApiClient\CourseList;
use App\ApiClient\EventCategoryHeading;
use App\ApiClient\EventCategoryHeadingList;
use App\ApiClient\EventPublisherList;
use App\ApiClient\ItemList;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\TaxClass;
use App\ApiClient\TaxTable;
use App\ApiClient\ToolList;
use App\Contracts\PooledReader;
use App\Http\Controllers\Admin\Courses\CourseTaxClasses;
use App\Http\Controllers\Admin\Events\Listings\ListingChoices;
use App\Http\Controllers\Admin\Events\Listings\ListingFieldset;
use App\Http\Controllers\Admin\InstructorPay\InstructorPayGroup;
use App\Http\Controllers\Admin\Store\ListedItemsChoice;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Events\EventChoices;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Events\EventActions;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The reads of an event's fields, as its page, which is its form, draws them ({@see ShowEvent}), asked together once
 * the event is read, each only where the caller may make it and the event says there is something to read:
 * a class's course (readCourse); the categories and the courses to choose from; the areas a registration
 * may open and the tools it may let its holder use, where the event has access and the admin may see them;
 * the areas the event may be held in, where it is not over and the person may change it; the places it is
 * posted to, where the person may read them and it is no later event of a run; a general event's tax
 * table, where the person may read it, and the first page of the Store items, where the person may choose
 * them; and the organization, whose zone, currency and limit of a door kept unlocked the fields are drawn
 * in. The page's next round asks the tax table a class's course names its classes from, where the course's
 * answer sets a line apart ({@see askAfterCourse()}), since it needs the course. A later page of the Store
 * items needs the cursor of the one before, and is read alone as the rows are drawn. Each read keeps the
 * gate its own class gives it, and nothing about the event is read before the event is given.
 *
 * It is bound for the request, and opening it forgets what an earlier opening asked.
 */
final class EventFormReader implements PooledReader
{
    /** The event, as readEvent answered it; null before the page opens it. */
    private ?CalendarEvent $event = null;

    /** The request, with what the form's last sending left; null before the page opens it. */
    private ?Request $request = null;

    /** Whether the reads were asked since the page opened. */
    private bool $asked = false;

    /** Whether the reads that need the course were asked since the page opened. */
    private bool $askedAfterCourse = false;

    /** @var ?PendingCall<Course> The class's course; null where it was not asked. */
    private ?PendingCall $course = null;

    /** Whether the class's course was made fit to show, which logs its refusal once. */
    private bool $courseShown = false;

    /** The class's course as it is drawn, once made fit to show. */
    private Course|ShownRefusal|null $shownCourse = null;

    /** @var ?PendingCall<EventCategoryHeadingList> The categories; null where they were not asked. */
    private ?PendingCall $categories = null;

    /** @var ?PendingCall<CourseList> The courses; null where they were not asked. */
    private ?PendingCall $courses = null;

    /** Whether the access choices are drawn: where the event has access. */
    private bool $accessShown = false;

    /** @var ?PendingCall<AccessAreaList> The areas a registration may open; null where they were not asked. */
    private ?PendingCall $accessAreas = null;

    /** @var ?PendingCall<ToolList> The tools a registration may let its holder use; null where they were not asked. */
    private ?PendingCall $accessTools = null;

    /** @var ?PendingCall<AreaSummaryList> The areas the event may be held in; null where they were not asked. */
    private ?PendingCall $areas = null;

    /** @var ?PendingCall<EventPublisherList> The places it may be posted to; null where they were not asked. */
    private ?PendingCall $listings = null;

    /** @var ?PendingCall<TaxTable> A general event's tax table; null where it was not asked. */
    private ?PendingCall $taxTable = null;

    /** @var ?PendingCall<ItemList> The first page of the Store items; null where it was not asked. */
    private ?PendingCall $items = null;

    /** @var ?PendingCall<TaxTable> The tax table a class's course names its classes from; null where it was not asked. */
    private ?PendingCall $classTaxTable = null;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $person  Whether the person may change the event.
     * @param  OrganizationTime  $organization  The organization the fields are drawn in.
     * @param  RefusalsForPeople  $refusals  Makes a refusal of the course fit to show.
     * @param  EventChoices  $choices  The categories, courses and areas to choose from.
     * @param  EventAccessChoices  $accessChoices  The areas and tools a registration may open.
     * @param  ListingChoices  $listingChoices  Where the event is posted.
     * @param  EventTaxClasses  $taxClasses  The tax classes a general event's lines are offered.
     * @param  CourseTaxClasses  $courseTaxClasses  The tax classes of a class's course, drawn read only.
     * @param  ListedItemsChoice  $itemChoices  The Store items a general event may list.
     * @param  InstructorPayGroup  $pay  A class's group Instructor pay.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly CurrentPerson $person,
        private readonly OrganizationTime $organization,
        private readonly RefusalsForPeople $refusals,
        private readonly EventChoices $choices,
        private readonly EventAccessChoices $accessChoices,
        private readonly ListingChoices $listingChoices,
        private readonly EventTaxClasses $taxClasses,
        private readonly CourseTaxClasses $courseTaxClasses,
        private readonly ListedItemsChoice $itemChoices,
        private readonly InstructorPayGroup $pay,
    ) {}

    /**
     * Say which event the page draws the fields of, forgetting what was asked before.
     *
     * @param  Request  $request  The page's request, with what the form's last sending left.
     * @param  CalendarEvent  $event  The event, as readEvent answered it.
     */
    public function open(Request $request, CalendarEvent $event): void
    {
        $this->request = $request;
        $this->event = $event;
        $this->asked = $this->askedAfterCourse = $this->accessShown = $this->courseShown = false;
        $this->shownCourse = null;
        $this->course = $this->categories = $this->courses = $this->accessAreas = $this->accessTools = null;
        $this->areas = $this->listings = $this->taxTable = $this->items = $this->classTaxTable = null;
    }

    /**
     * Ask, once, for every read of the fields that needs only the event, where the page opened one.
     */
    #[\Override]
    public function ask(): void
    {
        $event = $this->event;
        if ($this->asked || $event === null) {
            return;
        }
        $this->asked = true;
        $courseId = $event->course?->id;
        if ($courseId !== null) {
            $this->course = $this->pool->readCourse($courseId);
        }
        $this->categories = $this->pool->listEventCategories(limit: EventChoices::MOST);
        $this->courses = $this->pool->listCourses(limit: EventChoices::MOST);
        $this->accessShown = $event->access !== null;
        if ($this->accessShown) {
            $this->accessAreas = $this->accessChoices->askAreas($this->pool);
            $this->accessTools = $this->accessChoices->askTools($this->pool);
        }
        if ((new EventActions($event))->meetings && $this->person->mayCall('changeEvent')) {
            $this->areas = $this->pool->listEventAreas(limit: EventChoices::MOST);
        }
        $this->listings = $this->listingChoices->askForChange($this->pool, $event);
        if ($courseId === null) {
            $this->taxTable = $this->taxClasses->askChoices($this->pool);
            $this->items = $this->itemChoices->askFirstPage($this->pool);
        }
        $this->organization->ask();
    }

    /**
     * Ask, once the course is answered, for the tax table a class's course names its classes from, where
     * the course's answer sets a line apart ({@see CourseTaxClasses::askForClass()}).
     */
    public function askAfterCourse(): void
    {
        if ($this->askedAfterCourse || $this->course === null) {
            return;
        }
        $this->askedAfterCourse = true;
        $this->classTaxTable = $this->courseTaxClasses->askForClass($this->pool, $this->classCourse());
    }

    /**
     * What the event's fields draw from these reads, by the names its views take: each read's answer, or
     * its refusal fit to show.
     *
     * @return array{classCourse: Course|ShownRefusal|null, classTaxClasses: ?array{lines: list<array{0: string, 1: string, 2: string}>, refusal: ?ShownRefusal}, categories: list<EventCategoryHeading>|ShownRefusal, courses: list<Course>|ShownRefusal, accessChoices: ?array{areas: list<array{id: string, name: string, depth: int, retired: bool}>|ShownRefusal|null, tools: list<array{id: string, name: string, retired: bool}>|ShownRefusal|null, unlockLimit: ?int, unlockStart: int}, areas: list<AreaSummary>|ShownRefusal, pay: ?array{drawn: array{type: string, flatAmount: string, hourlyAmount: string, perAttendeeAmount: string, per: string, hours: string, percent: string, materialsFeeCounts: bool}, shares: list<array{personId: string, name: string, percent: string}>, fromCourse: ?bool, signature: string, currency: string, whyOff: ?string, once: bool}, listingChoices: ListingFieldset, taxChoices: ?array{classes: ?list<TaxClass>, refusal: ?ShownRefusal, mayTax: bool}, itemRows: list<array{id: string, name: string, shown: bool, chosen: bool, position: string}>|ShownRefusal|null}
     *
     * @throws \LogicException When the page has not said which event it draws.
     */
    public function drawn(): array
    {
        $event = $this->event ?? throw new \LogicException('The page has not said which event it draws.');
        $request = $this->request ?? throw new \LogicException('The page has not said which event it draws.');
        $this->ask();
        $this->askAfterCourse();
        $classCourse = $this->classCourse();
        $general = $event->course === null;

        return [
            'classCourse' => $classCourse,
            'classTaxClasses' => $this->courseTaxClasses->forClassAnswered($classCourse, $this->classTaxTable?->answer()),
            'categories' => $this->choices->categoriesOf(($this->categories ?? throw new \LogicException('The categories were not asked for.'))->answer()),
            'courses' => $this->choices->coursesOf(($this->courses ?? throw new \LogicException('The courses were not asked for.'))->answer()),
            'accessChoices' => $this->accessShown ? $this->accessChoices->aroundAnswered($event->access, self::firstMeetingSeconds($event), $this->accessAreas?->answer(), $this->accessTools?->answer()) : null,
            'areas' => $this->areas === null ? [] : $this->choices->areasOf($this->areas->answer()),
            'pay' => $this->pay->ofEvent($event),
            'listingChoices' => $this->listingChoices->forChangeAnswered($event, $this->listings?->answer()),
            'taxChoices' => $general ? $this->taxClasses->choicesAnswered($this->taxTable?->answer()) : null,
            // A general event's Store items; a class's are its course's, chosen on the course (EVT-45).
            'itemRows' => $general ? $this->itemChoices->rowsAnswered($event->itemIds ?? [], $request, $this->items?->answer()) : null,
        ];
    }

    /**
     * The class's course as readCourse answered it, or its refusal fit to show, made so once; null for a
     * general event.
     */
    private function classCourse(): Course|ShownRefusal|null
    {
        if (! $this->courseShown) {
            $this->courseShown = true;
            $read = $this->course?->answer();
            $this->shownCourse = $read instanceof Refusal ? $this->refusals->forPerson($read, 'readCourse') : $read;
        }

        return $this->shownCourse;
    }

    /**
     * The length of the event's first meeting, from which a door not kept unlocked yet starts.
     *
     * @param  CalendarEvent  $event  The event as readEvent answered it.
     * @return ?int Null for an event with no meeting yet.
     */
    private static function firstMeetingSeconds(CalendarEvent $event): ?int
    {
        $first = $event->meetings[0] ?? null;

        return $first === null ? null : max(0, $first->endsAt->getTimestamp() - $first->startsAt->getTimestamp());
    }
}
