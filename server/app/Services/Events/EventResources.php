<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\Events\AreaRepository;
use App\Contracts\Events\CourseRepository;
use App\Contracts\Events\EventCategoryRepository;
use App\Contracts\Events\RegistrationDetails;
use App\Contracts\Events\RosterCounts;
use App\Contracts\People\PersonPhotoFiles;
use App\Contracts\Permissions\BatchVisibility;
use App\Contracts\Permissions\TaughtRecords;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventAskType;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventState;
use App\Enums\Events\EventType;
use App\Enums\Payments\PaymentPluginUse;
use App\Http\Resources\Calendar\CalendarAsk;
use App\Http\Resources\Calendar\CalendarCancellation;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Http\Resources\Calendar\CalendarInstructor;
use App\Http\Resources\Calendar\CalendarMeeting;
use App\Http\Resources\Calendar\CalendarMissing;
use App\Http\Resources\Calendar\CalendarMove;
use App\Http\Resources\Calendar\CalendarNamed;
use App\Http\Resources\Calendar\CalendarOther;
use App\Http\Resources\Calendar\CalendarPlace;
use App\Http\Resources\Calendar\CalendarTerms;
use App\Http\Resources\Calendar\CalendarToSign;
use App\Http\Resources\Calendar\CalendarYours;
use App\Http\Resources\Calendar\MeetingArea;
use App\Http\Resources\Courses\WhoCanCome;
use App\Http\Resources\Courses\WhoCanComeLine;
use App\Http\Resources\EventChangeRequests\PendingChangeRequest;
use App\Http\Resources\Events\EventPicture;
use App\Http\Resources\Events\EventRecurrence;
use App\Http\Resources\Events\PricingLevel;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\People\PostalAddress;
use App\Http\Resources\Pricing\LineTypeTaxClass;
use App\Http\Resources\Reference;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Services\Courses\CourseCertifications;
use App\Services\Documents\AttachedDocumentResources;
use App\Services\EventChangeRequests\ClassSignUps;
use App\Services\EventChangeRequests\EventChangeRequestReader;
use App\Services\EventListings\EventListingResources;
use App\Services\InstructorPay\PayArrangementReader;
use App\Services\Items\ListedItems;
use App\Services\Registrations\EventPurchases;
use App\Support\Api\Caller;
use App\Support\Documents\MarkdownText;
use App\Support\Events\AgeWords;
use App\Support\Events\AreaDetails;
use App\Support\Events\CalendarViewer;
use App\Support\Events\EventAccess;
use App\Support\Events\EventRuleSet;
use App\Support\Events\GuestRule;
use App\Support\Events\ManagedEventDetails;
use App\Support\Events\MeetingArea as SupportMeetingArea;
use App\Support\Events\PricingLevelDetails;
use App\Support\Events\RegistrationDetail;
use App\Support\Events\RegistrationOther;
use App\Support\Events\RosterCount;
use App\Support\Events\RosterTypes;
use App\Support\Files\PictureUrls;
use App\Support\PublicId;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The answers of the tags events and calendar (docs/design.md EVT-1, EVT-2, EVT-6, EVT-12, EVT-29), built
 * in one place from the records and what the areas, categories and courses parts answer. The calendar's
 * answer names no person but those who teach each event, and carries an online link, and the other facts
 * that manage an event, only to a caller who reads every event. A caller who may read an event's roster is also told how many are registered, when its
 * attendance was submitted, and at each meeting how many are checked in and marked no-shows, each a count
 * of people registered by name, with the guests among those registered and those checked in, and its
 * roster type in force; the counts are read only for those events. The caller who has just submitted an event's attendance is told when.
 */
final readonly class EventResources
{
    /**
     * @param  EventRepository  $repository  The events, their meetings, categories and age lines.
     * @param  EventSeats  $seats  How the seats stand.
     * @param  AgeLineCheck  $ageLines  A line for every band.
     * @param  EventDays  $days  The day a meeting starts on, and whether an event is over.
     * @param  AreaRepository  $areas  The areas' names and addresses.
     * @param  EventCategoryRepository  $categories  The categories' names.
     * @param  CourseRepository  $courses  The courses' names.
     * @param  ConnectionResolverInterface  $connections  Reads the last meeting of each run. Its default connection is asked at each call.
     * @param  EventTermsReader  $terms  Each event's terms.
     * @param  RegistrationDetails  $registrations  What each event is to the caller, as the registrations part answers it.
     * @param  EventRules  $rules  What each event is and who can come, a class's from its course.
     * @param  EventAccessPlaces  $places  What each event's registrations open, each place by its summary.
     * @param  CourseCertifications  $certifications  What each class's course requires before registering.
     * @param  WaitlistModes  $modes  The way each event's waiting list works.
     * @param  EventInstructors  $instructors  Who teaches each event.
     * @param  TaughtRecords  $permissions  Whether the caller may take each event's attendance, and read its roster.
     * @param  PersonPhotoFiles  $photos  Which instructors gave a photo.
     * @param  RosterCounts  $counts  How each roster stands, for a caller who may read it.
     * @param  EventChangeRequestReader  $changeRequests  The request each class has waiting, for a caller who may read it.
     * @param  ClassSignUps  $signUps  Which classes anybody is signed up for, for an instructor who may ask to move or cancel them.
     * @param  PayArrangementReader  $pay  How each event's instructors are paid, for a caller who sees money.
     * @param  RosterTypes  $rosterTypes  Each class's roster type in force, from its course's.
     * @param  EventListingResources  $listings  Where each event is posted, for an admin's read.
     * @param  EventPictures  $pictures  Each event's picture: a general event's own, and a class's its course's.
     * @param  AttachedDocumentResources  $documents  The documents each class's course carries, those the caller may read.
     * @param  EventRanges  $ranges  What a cancel or a move of each event would change, for an admin's read.
     * @param  EventLinks  $links  The links each event lists of its own, and who is given them.
     * @param  EventAgreements  $agreements  What each event asks to be signed.
     * @param  BatchVisibility  $visible  What the caller sees of the names of the other people they may register, read for them all at once.
     * @param  ListedItems  $items  The Store items each lists.
     * @param  PictureUrls  $addresses  The URL of each instructor's photo and of each event's picture.
     */
    public function __construct(
        private EventRepository $repository,
        private EventSeats $seats,
        private AgeLineCheck $ageLines,
        private EventDays $days,
        private AreaRepository $areas,
        private EventCategoryRepository $categories,
        private CourseRepository $courses,
        private ConnectionResolverInterface $connections,
        private EventTermsReader $terms,
        private RegistrationDetails $registrations,
        private EventRules $rules,
        private EventAccessPlaces $places,
        private CourseCertifications $certifications,
        private WaitlistModes $modes,
        private EventInstructors $instructors,
        private TaughtRecords $permissions,
        private PersonPhotoFiles $photos,
        private RosterCounts $counts,
        private EventChangeRequestReader $changeRequests,
        private ClassSignUps $signUps,
        private PayArrangementReader $pay,
        private RosterTypes $rosterTypes,
        private EventListingResources $listings,
        private EventPictures $pictures,
        private AttachedDocumentResources $documents,
        private EventRanges $ranges,
        private EventLinks $links,
        private EventAgreements $agreements,
        private BatchVisibility $visible,
        private ListedItems $items,
        private PictureUrls $addresses,
    ) {}

    /**
     * Events as the calendar answers them: whole, but for an event for members to a caller outside its
     * audience who does not teach it, which is answered short (docs/design.md EVT-2, EVT-11, R402): its id, title, who can come, meetings, canceling,
     * whether it is over and its last move without its reason, a class's course, which anyone reads (EVT-17),
     * and, read by its id, the words that say who it is for. The short answer gives nothing of where it is held.
     *
     * @param  list<Event>  $events  The events.
     * @param  CalendarViewer  $viewer  Who reads them, for the price they would pay and whether they are in the audience of the events for members.
     * @param  ?Person  $caller  The person signed in, who is told what each event is to them; null for none.
     * @param  bool  $byId  Whether the event was read by its id, so a short answer also says who it is for.
     * @param  ?Caller  $asking  The call, which says whether the person may take each event's attendance; null to answer that they may not.
     * @param  bool  $submitted  Whether the caller has just submitted the events' attendance, and so is told when, even where their right over the class ended with it.
     * @param  bool  $audienceLifted  Whether an event walk-in code lifts the audience for this read (EVT-40), so an event for members is answered whole to a caller outside it, at the price they would pay, and with no picture, whose bytes such a reader is not given.
     * @param  bool  $everyEvent  Whether the caller reads every event ({@see EventAudiences::readsEveryEvent()}), and so is answered each event whole, whatever its audience, with the facts that manage it (ADM-1, EVT-26): where each is posted where it was read by its id.
     * @param  bool  $withOthers  Whether what each event answered whole is to the caller also names the other people they may register (EVT-3): for the read of one event alone.
     * @param  bool  $withItems  Whether each event answered whole gives the Store items it lists (EVT-45), as the list kept to the caller's own events gives them; a read by id gives them either way.
     * @return list<CalendarEvent> In the order given.
     */
    public function calendar(array $events, CalendarViewer $viewer, ?Person $caller = null, bool $byId = false, ?Caller $asking = null, bool $submitted = false, bool $audienceLifted = false, bool $everyEvent = false, bool $withOthers = false, bool $withItems = false): array
    {
        $outside = $audienceLifted || $everyEvent ? null : $viewer->excluded;
        $audiences = [];
        $rules = $this->rules->of($events);
        foreach ($rules as $key => $set) {
            $audiences[$key] = $set->whoCanCome->audience;
        }
        // A person who teaches an event for members is answered it whole, wherever they stand (EVT-11).
        $taught = $outside === null || $caller === null ? [] : $this->instructors->taughtBy($caller, array_values(array_filter($events, static fn (Event $event): bool => $audiences[$event->id] === EventAudience::Members)));
        $shown = $outside === null ? $events : array_values(array_filter($events, static fn (Event $event): bool => $audiences[$event->id] !== EventAudience::Members || in_array($event->id, $taught, true)));
        $whole = [];
        $rights = $asking === null || $shown === [] ? [[], [], [], [], [], [], []] : $this->rosterRights($asking, $shown, $caller !== null);
        $managed = $everyEvent ? $this->getManagedDetails($shown, $rules, $rights, rows: ! $byId) : [];
        // A walk-in code's answer carries no picture: its reader is not given the bytes (EVT-40, EVT-38).
        foreach ($this->whole($shown, $viewer, $caller, rules: $everyEvent ? $rules : null, rights: $rights, submitted: $submitted ? array_map(static fn (Event $event): int => $event->id, $shown) : [], withPictures: ! $audienceLifted, presentedTo: $asking ?? Caller::nobody(), managed: $managed, everyEvent: $everyEvent, withOthers: $withOthers && $caller !== null, withItems: $byId || $withItems) as $index => $answer) {
            $whole[$shown[$index]->id] = $answer;
        }
        if ($outside === null) {
            return array_values($whole);
        }
        $short = array_values(array_filter($events, static fn (Event $event): bool => ! isset($whole[$event->id])));
        $meetings = $this->repository->meetingsOf($short);
        $rules = $this->rules->of($short);
        $teaching = $this->teachingYours($short, $meetings, $caller, $asking);
        $closed = $this->teachingClosed($short, $meetings, $caller, $caller === null ? [] : $this->instructors->of($short));
        // A class's course is read by anyone, so the short answer names it (EVT-2, EVT-17).
        $courses = $this->courses->getByKeys(array_values(array_unique(array_filter(array_map(static fn (Event $event): ?int => $event->course_id, $short), static fn (?int $key): bool => $key !== null))));

        return array_map(fn (Event $event): CalendarEvent => $whole[$event->id] ?? new CalendarEvent(
            $event->publicId(),
            $rules[$event->id]->title,
            $this->whoCanCome($rules[$event->id]),
            $this->getMeetingResources($meetings[$event->id] ?? []),
            false,
            cancellation: self::cancellation($event),
            course: $event->course_id === null || ! isset($courses[$event->course_id]) ? null : new CalendarNamed($courses[$event->course_id]->id, $courses[$event->course_id]->name),
            forWhom: $byId ? $outside->message : null,
            over: $this->repository->isOver($meetings[$event->id] ?? []),
            move: self::move($event, false),
            yours: $teaching[$event->id] ?? null,
            teachingClosedAt: $closed[$event->id] ?? null,
            inRun: ($teaching[$event->id] ?? null)?->maySetLinks === true ? self::inRun($event) : null,
        ), $events);
    }

    /**
     * What each event answered short is to a caller who teaches it (EVT-11): what concerns teaching it,
     * whether they may take its attendance and whether a move or a cancel of theirs would be made at once,
     * and of registering what is so for them as for any person outside its audience. Nothing for an event
     * they do not teach, and nothing asked at all where they teach none.
     *
     * @param  list<Event>  $events  The events answered short.
     * @param  array<int, list<EventMeeting>>  $meetings  Their meetings, by their row keys.
     * @param  ?Person  $caller  The person signed in; null for none.
     * @param  ?Caller  $asking  The call; null to tell nothing.
     * @return array<int, CalendarYours> By the events' row keys.
     */
    private function teachingYours(array $events, array $meetings, ?Person $caller, ?Caller $asking): array
    {
        if ($caller === null || $asking === null || $events === []) {
            return [];
        }
        $keys = $this->instructors->taughtBy($caller, $events);
        $taught = array_values(array_filter($events, static fn (Event $event): bool => in_array($event->id, $keys, true)));
        if ($taught === []) {
            return [];
        }
        $details = $this->registrations->listForPerson($caller, $taught, $asking);
        [$takers, , , $askers, $messagers, $setters, $submitters] = $this->rosterRights($asking, $taught, true);
        $movable = $this->movable($taught, $meetings, $askers);
        $resources = [];
        foreach ($taught as $event) {
            if (isset($details[$event->id])) {
                $resources[$event->id] = self::getYoursResource($details[$event->id], in_array($event->id, $takers, true), in_array($event->id, $submitters, true), in_array($event->id, $movable, true), self::mayMessage($event, $messagers), self::mayMessage($event, $setters));
            }
        }

        return $resources;
    }

    /**
     * When each of some events closed to its instructors, for a caller named as one of them (EVT-11): an
     * event that would count for them, published or private, not canceled and registered for here, whose
     * meetings have all ended and whose attendance is not submitted, and whose relationship `instructor`
     * no longer holds for them, which is then because the organization's days have passed since its last
     * meeting ended ({@see EventInstructors::getAuthorizationEndsAt()}). Nothing asked where they are named on none.
     *
     * @param  list<Event>  $events  The events.
     * @param  array<int, list<EventMeeting>>  $meetings  Their meetings, by their row keys.
     * @param  ?Person  $caller  The person signed in; null for none.
     * @param  array<int, list<Person>>  $taught  Who is named on each, by their row keys.
     * @return array<int, \DateTimeImmutable> By the events' row keys.
     */
    private function teachingClosed(array $events, array $meetings, ?Person $caller, array $taught): array
    {
        if ($caller === null) {
            return [];
        }
        $now = $this->days->now();
        $ends = [];
        foreach ($events as $event) {
            $named = in_array($caller->id, array_map(static fn (Person $person): int => $person->id, $taught[$event->id] ?? []), true);
            $own = $meetings[$event->id] ?? [];
            if (! $named || $own === [] || $event->attendance_submitted_at !== null || $event->canceled_at !== null
                || $event->registration !== EventRegistration::Here || ($event->published_at === null && ! $event->private)) {
                continue;
            }
            $last = max(array_map(static fn (EventMeeting $meeting): \DateTimeImmutable => \DateTimeImmutable::createFromInterface($meeting->ends_at), $own));
            if ($last <= $now) {
                $ends[$event->id] = $last;
            }
        }
        if ($ends === []) {
            return [];
        }
        $still = $this->instructors->taughtBy($caller, array_values(array_filter($events, static fn (Event $event): bool => isset($ends[$event->id]))));
        $closed = [];
        foreach ($ends as $key => $last) {
            if (! in_array($key, $still, true)) {
                $closed[$key] = $this->instructors->getAuthorizationEndsAt($last);
            }
        }

        return $closed;
    }

    /**
     * Events answered whole, as a caller in their audience and the admins read them.
     *
     * @param  list<Event>  $events  The events.
     * @param  CalendarViewer  $viewer  Who reads them, for the price they would pay.
     * @param  ?Person  $caller  The person signed in, who is told what each event is to them; null for none.
     * @param  ?array<int, EventRuleSet>  $rules  What each is, as read already; null to read it here.
     * @param  array{0: list<int>, 1: list<int>, 2: list<int>, 3: list<int>, 4: list<int>, 5: list<int>, 6: list<int>}  $rights  The row keys of the events whose attendance the caller may take, then of those whose roster they may read, then of those whose waiting request to move or cancel them they are told of, then of those they may ask to move or cancel, then of those whose people registered they may message, then of those whose links they may set, then of those whose attendance they may submit, as {@see rosterRights()} answers them.
     * @param  list<int>  $submitted  The row keys of the events whose attendance the caller has just submitted, who is told when whatever their right now.
     * @param  bool  $withPictures  Whether each event's picture is given; false for a read whose reader is not given its bytes.
     * @param  ?Caller  $presentedTo  Who is calling, who is presented the documents of each class's course they may read; null for none.
     * @param  array<int, ManagedEventDetails>  $managed  The facts that manage each event, by its row key, for a caller who reads every event; none for any other.
     * @param  ?bool  $everyEvent  Whether the caller reads every event, where it was asked already; null to ask it where the links need it.
     * @param  bool  $withOthers  Whether each names the other people the caller may register.
     * @param  bool  $withItems  Whether each gives the Store items it lists, read for the page at once; left out otherwise.
     * @return list<CalendarEvent> In the order given.
     */
    private function whole(array $events, CalendarViewer $viewer, ?Person $caller, ?array $rules = null, array $rights = [[], [], [], [], [], [], []], array $submitted = [], bool $withPictures = true, ?Caller $presentedTo = null, array $managed = [], ?bool $everyEvent = null, bool $withOthers = false, bool $withItems = false): array
    {
        if ($events === []) {
            return [];
        }
        $meetings = $this->repository->meetingsOf($events);
        $rules ??= $this->rules->of($events);
        $seats = $this->seats->of($events, $rules);
        $soldOut = $this->seats->soldOutLevels($events, $rules);
        // Each meeting's areas, the first of the first meeting the calendar's place, read for the page at once (EVT-25).
        $meetingAreas = $this->repository->meetingAreasOf($events);
        $areas = $this->areas->getByKeys(array_values(array_unique(array_map(static fn (SupportMeetingArea $area): int => $area->areaKey, array_merge([], ...array_values($meetingAreas))))));
        $courses = $this->courses->getByKeys(array_values(array_unique(array_filter(array_map(static fn (Event $event): ?int => $event->course_id, $events), static fn (?int $key): bool => $key !== null))));
        $categories = $this->categories->getByKeys(array_values(array_unique(array_merge([], ...array_values(array_map(static fn (EventRuleSet $set): array => $set->categoryKeys, $rules))))));
        $yours = $caller === null ? [] : $this->registrations->listForPerson($caller, $events, $presentedTo ?? Caller::nobody());
        // The other people the caller may register are named on the read of one event alone (EVT-3).
        $others = [];
        if ($withOthers && $caller !== null) {
            $found = [];
            foreach ($events as $event) {
                $found[$event->id] = $this->registrations->listOthers($caller, $event);
            }
            // What the caller sees of each one's name is read for them all at once.
            $people = [];
            foreach (array_merge([], ...array_values($found)) as $other) {
                $people[$other->person->id] = $other->person;
            }
            $seen = $people === [] ? [] : $this->visible->listVisibleClasses($presentedTo ?? Caller::nobody(), array_values($people));
            foreach ($found as $key => $named) {
                $others[$key] = array_map(static fn (RegistrationOther $other): CalendarOther => CalendarOther::of($other, $seen[$other->person->public_id] ?? []), $named);
            }
        }
        $courseKeys = array_values(array_filter(array_map(static fn (Event $event): ?int => $event->course_id, $events), static fn (?int $key): bool => $key !== null));
        $required = $this->certifications->requiredOf($courseKeys);
        $granted = $this->certifications->grantedOf($courseKeys);
        $reserved = $this->registrations->getWaitlistReservedUntilByEvent($events);
        $taught = $this->instructors->of($events);
        $withPhoto = $this->photos->getGivenPhotos(array_values(array_unique(array_map(static fn (Person $person): int => $person->id, array_merge([], ...array_values($taught))))));
        [$takers, $readers, $changeReaders, $askers, $messagers, $setters, $submitters] = $rights;
        // Counted only for the events whose roster the caller may read, and not at all where there is none.
        $readable = array_values(array_filter($events, static fn (Event $event): bool => in_array($event->id, $readers, true)));
        $counts = $readable === [] ? [] : $this->counts->getCountsByEvent($readable);
        $pending = $this->pendingChangeRequests($changeReaders);
        $movable = $yours === [] ? [] : $this->movable($events, $meetings, $askers);
        $closed = $this->teachingClosed($events, $meetings, $caller, $taught);
        // A class's picture is its course's, read with the general events' own, however many there are.
        $pictures = $withPictures ? $this->pictures->of($events) : [];
        // A class's documents are its course's, read for the page at once and kept to those the caller may read (CNT-7).
        $documents = $presentedTo === null || $courseKeys === [] ? [] : $this->documents->ofCourses(array_values(array_unique($courseKeys)), $presentedTo);
        // The Store items each lists, a class's its course's, read for the page at once, and only where the answer gives them (EVT-45).
        $items = $withItems ? $this->items->idsOfEach($events) : [];
        // The links each event lists of its own, read for the page at once, and given only to those its rule gives them (EVT-11).
        $linked = $presentedTo === null ? [] : $this->links->givenTo($presentedTo, $events, $everyEvent, $caller);
        $links = $this->links->of($linked);
        // What each event asks to be signed, read for the page at once by the one function that decides it.
        $agreements = array_map(static fn (array $asked): array => array_map(static fn (array $one): CalendarToSign => CalendarToSign::of(['documentId' => $one['document']->public_id, 'versionNumber' => $one['version']->number, 'title' => $one['version']->title]), $asked), $this->agreements->ofEach($events, $rules));

        return array_map(function (Event $event) use ($agreements, $meetings, $meetingAreas, $rules, $seats, $soldOut, $areas, $courses, $categories, $viewer, $yours, $required, $reserved, $taught, $withPhoto, $takers, $messagers, $counts, $submitted, $granted, $pending, $movable, $closed, $pictures, $documents, $presentedTo, $managed, $setters, $linked, $links, $submitters, $others, $items, $withItems): CalendarEvent {
            $own = $meetings[$event->id] ?? [];
            $details = $managed[$event->id] ?? null;
            $set = $rules[$event->id];
            $course = $event->course_id === null ? null : ($courses[$event->course_id] ?? null);
            $firstArea = $own === [] ? null : (($meetingAreas[$own[0]->id] ?? [])[0] ?? null);
            $area = $firstArea === null || $event->place_type !== EventPlaceType::Area ? null : ($areas[$firstArea->areaKey] ?? null);
            // What the checkout of its seats asks, for anyone, given only where a seat at it can cost anything (PAY-4).
            $pays = self::seatCanCost($event, $set);
            // A retired level is shown to whoever manages the event alone (EVT-43).
            $shownLevels = $details !== null ? $set->pricingLevels : $set->offered();
            $lowest = $set->lowest($viewer->priceFor(), $soldOut[$event->id])?->totalMoney($viewer->priceFor());
            $named = [];
            foreach ($set->categoryKeys as $key) {
                if (isset($categories[$key])) {
                    $named[] = new CalendarNamed($categories[$key]->id, $categories[$key]->name);
                }
            }

            return new CalendarEvent(
                $event->publicId(),
                $set->title,
                $this->whoCanCome($set),
                $this->getMeetingResources($own, $counts[$event->id] ?? null, $meetingAreas, $areas),
                true,
                cancellation: self::cancellation($event),
                description: $set->description,
                descriptionText: MarkdownText::plain($set->description),
                type: $event->course_id === null ? EventType::GeneralEvent : EventType::ClassOfCourse,
                course: $course === null ? null : new CalendarNamed($course->id, $course->name),
                categories: $named,
                place: self::placeOf($event, $area),
                registration: $event->registration,
                seats: $seats[$event->id]->withWaitlist($this->takesRegistrations($event, $own), $reserved[$event->id] ?? null),
                pricingLevels: array_map(static fn (PricingLevelDetails $level): PricingLevel => PricingLevel::of($level, in_array($level->key, $soldOut[$event->id], true)), $shownLevels),
                priceFor: $viewer->priceFor(),
                lowestPrice: $lowest === null ? null : Money::of($lowest),
                severalPricingLevels: $set->several(),
                checkoutUse: $pays ? PaymentPluginUse::forCheckout(false, EventPurchases::SAVES_METHOD, []) : null,
                savesMethod: $pays ? EventPurchases::SAVES_METHOD : null,
                asks: $this->asks($set, $agreements[$event->id] ?? []),
                agreementsAsked: $set->agreementsAsked,
                pricingLevelChangeHoursBefore: $set->course === null ? $event->pricing_level_change_hours_before : $set->course->pricingLevelChangeHoursBefore,
                pricingLevelChangeAllowed: $set->course === null ? $event->pricing_level_change_allowed : $set->course->pricingLevelChangeAllowed,
                registrationClosesHoursBefore: $event->registration_closes_hours_before,
                cancelHoursBefore: $event->cancel_hours_before,
                cancellationFeePercent: $event->cancellation_fee_percent,
                keepsMaterialsFee: $set->keepsMaterialsFee,
                itemIds: $withItems ? $items[$event->id] ?? [] : null,
                agreements: $agreements[$event->id] ?? [],
                dateOfBirthAsked: $this->ageLines->asksAge($set->whoCanCome->ageLines),
                over: $this->repository->isOver($own),
                started: $this->repository->hasStarted($own),
                move: self::move($event, true),
                terms: $this->getTermsResource($event, $own),
                yours: isset($yours[$event->id]) ? self::getYoursResource($yours[$event->id], in_array($event->id, $takers, true), in_array($event->id, $submitters, true), in_array($event->id, $movable, true), self::mayMessage($event, $messagers), self::mayMessage($event, $setters), $others[$event->id] ?? null) : null,
                note: $event->note,
                guestLimit: GuestRule::limitOf($event, $set, $event->course_id !== null && isset($required[$event->course_id])),
                requiredCertifications: array_map(Reference::of(...), $event->course_id === null ? [] : ($required[$event->course_id] ?? [])),
                grantedCertifications: array_map(Reference::of(...), $event->course_id === null ? [] : ($granted[$event->course_id] ?? [])),
                waitlistMode: $this->modes->of($event),
                instructors: array_map(fn (Person $person): CalendarInstructor => CalendarInstructor::of($person, isset($withPhoto[$person->id]) ? $this->addresses->ofEventInstructor($event->publicId(), $person->publicId(), $withPhoto[$person->id]->keptAt) : null), $taught[$event->id] ?? []),
                registeredCount: isset($counts[$event->id]) ? $counts[$event->id]->registered : null,
                registeredGuestCount: isset($counts[$event->id]) ? $counts[$event->id]->registeredGuests : null,
                rosterType: isset($counts[$event->id]) ? $this->rosterTypes->inForce($course?->rosterType) : null,
                attendanceSubmittedAt: isset($counts[$event->id]) || in_array($event->id, $submitted, true) ? $event->attendance_submitted_at : null,
                teachingClosedAt: $closed[$event->id] ?? null,
                pendingChangeRequest: $pending[$event->id] ?? null,
                picture: isset($pictures[$event->id]) ? EventPicture::of($pictures[$event->id][0], $pictures[$event->id][1], $this->addresses->ofEventPicture($event->publicId(), $pictures[$event->id][0]->publicId())) : null,
                documents: $event->course_id === null || $presentedTo === null ? null : $documents[$event->course_id] ?? [],
                links: in_array($event->id, $linked, true) ? $links[$event->id] ?? [] : null,
                // Told to whoever may set its links, who chooses how far a change reaches, and to the admins (EVT-11, EVT-15).
                inRun: ($details !== null || (isset($yours[$event->id]) && self::mayMessage($event, $setters))) ? self::inRun($event) : null,
                state: $details?->state,
                private: $details?->private,
                onlineLink: $details?->onlineLink,
                lengthSeconds: $details?->lengthSeconds,
                recordedAt: $details?->recordedAt,
                createdAt: $details?->createdAt,
                publishedAt: $details?->publishedAt,
                firstOfRunId: $details?->firstOfRunId,
                runEndsOn: $details?->runEndsOn,
                recurrence: $details?->recurrence,
                access: $details?->access,
                waitlistModeOwn: $details?->waitlistModeOwn,
                instructorsNotCertified: $details?->instructorsNotCertified,
                mayTakeAttendance: $details?->mayTakeAttendance,
                maySubmitAttendance: $details?->maySubmitAttendance,
                payArrangement: $details?->payArrangement,
                listings: $details?->listings,
                ranges: $details?->ranges,
                taxClasses: $details?->taxClasses,
            );
        }, $events);
    }

    /**
     * Whether a seat at an event can cost anything, whoever buys it: it is registered for here, and a
     * member's price, a nonmember's price or a materials fee of a level it offers is above zero. It does not depend on who
     * reads it, so no rule of who pays which price is repeated here. A price or a fee that is not set is
     * nothing to pay.
     *
     * @param  Event  $event  The event.
     * @param  EventRuleSet  $set  What it is, with its prices.
     */
    private static function seatCanCost(Event $event, EventRuleSet $set): bool
    {
        if ($event->registration !== EventRegistration::Here) {
            return false;
        }
        foreach ($set->offered() as $level) {
            foreach ([$level->memberPrice, $level->nonmemberPrice, $level->materialsFee] as $amount) {
                if ($amount !== null && $amount->amount > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * What the admins who run events are told of each event beside what the calendar answers (docs/design.md
     * ADM-1, EVT-26, EVT-29, CERT-11, INS-3, PAY-67), read for the page at once, in a number of statements
     * that does not grow with it.
     *
     * @param  list<Event>  $events  The events.
     * @param  array<int, EventRuleSet>  $rules  What each is, as read already.
     * @param  array{0: list<int>, 1: list<int>, 2: list<int>, 3: list<int>, 4: list<int>, 5: list<int>, 6: list<int>}  $rights  The caller's rights over each event's roster, as {@see rosterRights()} answers them.
     * @param  bool  $rows  Whether they are the rows of a list, built without where each is posted.
     * @return array<int, ManagedEventDetails> By the events' row keys.
     */
    private function getManagedDetails(array $events, array $rules, array $rights, bool $rows): array
    {
        if ($events === []) {
            return [];
        }
        [$takers, $readers, , , , , $submitters] = $rights;
        $runEnds = $this->runEnds($events);
        $firsts = [];
        // A run's rule is kept on its first event, read in the same statement as the first event's id.
        $runRules = [];
        $firstKeys = array_values(array_unique(array_filter(array_map(static fn (Event $event): ?int => $event->first_of_run_event_id, $events), static fn (?int $key): bool => $key !== null)));
        foreach ($this->repository->byKeys($firstKeys) as $first) {
            $firsts[$first->id] = $first->publicId();
            $runRules[$first->id] = $first->recurrence;
        }
        $stored = $this->repository->accessOf($events);
        $access = $this->places->getResources(array_map(static fn (Event $event): EventAccess => $stored[$event->id], $events));
        // Read for every caller, in a few statements for the page: the answer writer gives it only to one who sees money.
        $pay = $this->pay->ofEvents($events);
        $listings = $rows ? [] : $this->listings->ofEvents($events);
        $ranges = $rows ? [] : $this->ranges->countsOf($events);
        // Who teaches a class without holding its course's instructor certification now: the class keeps them (CERT-11).
        $classes = [];
        foreach ($events as $event) {
            if ($event->course_id !== null) {
                $classes[$event->id] = $event->course_id;
            }
        }
        $notCertified = $classes === [] ? [] : $this->certifications->notCertifiedToTeach($classes, $this->instructors->of(array_values(array_filter($events, static fn (Event $event): bool => $event->course_id !== null))));
        $details = [];
        foreach ($events as $index => $event) {
            $details[$event->id] = new ManagedEventDetails(
                $event->state(),
                $event->private,
                $event->online_link,
                $rules[$event->id]->lengthSeconds,
                $event->recorded_at,
                $event->created_at,
                $event->published_at,
                $event->first_of_run_event_id === null ? null : ($firsts[$event->first_of_run_event_id] ?? null),
                $runEnds[$event->first_of_run_event_id ?? $event->id] ?? null,
                EventRecurrence::ofText($event->first_of_run_event_id === null ? $event->recurrence : ($runRules[$event->first_of_run_event_id] ?? null)),
                $access[$index],
                $event->waitlist_mode !== null,
                $notCertified[$event->id] ?? [],
                in_array($event->id, $readers, true) ? in_array($event->id, $takers, true) : null,
                in_array($event->id, $readers, true) ? in_array($event->id, $submitters, true) : null,
                $pay[$event->id] ?? null,
                $rows ? null : ($listings[$event->id] ?? null),
                // Read from the event's own levels; a class's lines are its course's to set apart.
                $event->course_id === null ? LineTypeTaxClass::setApart($rules[$event->id]->pricingLevels) : null,
                $rows ? null : ($ranges[$event->id] ?? null),
            );
        }

        return $details;
    }

    /**
     * Who can come, as the API gives it: who it is for and the line for every age band as the bands are set
     * now.
     *
     * @param  EventRuleSet  $set  What the event is and who can come.
     */
    private function whoCanCome(EventRuleSet $set): WhoCanCome
    {
        return new WhoCanCome($set->whoCanCome->audience, array_map(static fn (array $band): WhoCanComeLine => WhoCanComeLine::of($band['band'], $band['line']), $this->ageLines->forEveryBand($set->whoCanCome->ageLines)));
    }

    /**
     * The summary of the area an event is held in; null for none.
     *
     * @param  ?AreaDetails  $area  The area; null where the event names none.
     */
    private static function summary(?AreaDetails $area): ?Reference
    {
        if ($area === null) {
            return null;
        }
        $id = PublicId::fromText($area->id);

        return $id instanceof PublicId ? Reference::byId($id, $area->name) : null;
    }

    /**
     * Where an event is held, as its whole answer gives it: the area with its address, online, or the words
     * of a place elsewhere; null for a draft with no place yet. The short answer, which {@see calendar()}
     * gives a caller outside the audience of an event for members, gives no place at all (EVT-2).
     *
     * @param  Event  $event  The event.
     * @param  ?AreaDetails  $area  The area it is held in; null where it names none.
     */
    private static function placeOf(Event $event, ?AreaDetails $area): ?CalendarPlace
    {
        return match ($event->place_type) {
            null => null,
            EventPlaceType::Area => new CalendarPlace(EventPlaceType::Area, self::summary($area), PostalAddress::of($area?->address), null),
            EventPlaceType::Online => new CalendarPlace(EventPlaceType::Online, null, null, null),
            EventPlaceType::Elsewhere => new CalendarPlace(EventPlaceType::Elsewhere, null, null, $event->place_words),
        };
    }

    /**
     * An event's last move after it was published, as the calendar gives it; null for none. Its reason is
     * given only with the whole answer, which {@see calendar()} gives a caller in the event's audience
     * (EVT-2); the short answer says when it moved.
     *
     * @param  Event  $event  The event.
     * @param  bool  $whole  Whether the event is answered whole to this caller.
     */
    private static function move(Event $event, bool $whole): ?CalendarMove
    {
        return $event->moved_at === null || $event->move_reason === null ? null : new CalendarMove($event->moved_at, $whole ? $event->move_reason : null);
    }

    /**
     * An event's canceling as the calendar gives it; null while it is not canceled.
     *
     * @param  Event  $event  The event.
     */
    private static function cancellation(Event $event): ?CalendarCancellation
    {
        return $event->canceled_at === null || $event->cancel_reason === null ? null : new CalendarCancellation($event->canceled_at, $event->cancel_reason);
    }

    /**
     * An event's meetings as the calendar gives them.
     *
     * @param  list<EventMeeting>  $meetings  Its meetings, the first first.
     * @param  ?RosterCount  $counts  How its roster stands, for a caller who may read it; null to leave the counts out.
     * @param  ?array<int, list<SupportMeetingArea>>  $meetingAreas  The areas each meeting names, by its row key, for the whole answer; null to leave them out, as the short answer does.
     * @param  array<int, AreaDetails>  $areas  Those areas, by their row keys.
     * @return list<CalendarMeeting>
     */
    private function getMeetingResources(array $meetings, ?RosterCount $counts = null, ?array $meetingAreas = null, array $areas = []): array
    {
        return array_map(fn (EventMeeting $meeting): CalendarMeeting => new CalendarMeeting(
            $meeting->publicId(),
            $meeting->starts_at,
            $meeting->ends_at,
            $this->days->dayOf($meeting->starts_at),
            $counts === null ? null : ($counts->checkedIn[$meeting->id] ?? 0),
            $counts === null ? null : ($counts->noShows[$meeting->id] ?? 0),
            $counts === null ? null : ($counts->guestsCheckedIn[$meeting->id] ?? 0),
            $meetingAreas === null ? null : array_values(array_filter(array_map(static function (SupportMeetingArea $area) use ($areas): ?MeetingArea {
                $reference = self::summary($areas[$area->areaKey] ?? null);

                return $reference === null ? null : new MeetingArea($reference, $area->startsAt, $area->endsAt);
            }, $meetingAreas[$meeting->id] ?? []))),
        ), $meetings);
    }

    /**
     * An event's terms as the calendar gives them.
     *
     * @param  Event  $event  The event.
     * @param  list<EventMeeting>  $meetings  Its meetings, the first first.
     */
    private function getTermsResource(Event $event, array $meetings): CalendarTerms
    {
        $terms = $this->terms->termsOf($event, $meetings);

        return new CalendarTerms($terms->cancelHoursBefore, $terms->cancellationFeePercent, $terms->fullRefundUntil, $terms->closesAt, $terms->closesHoursBefore);
    }

    /**
     * Whether an event takes registrations now: published and not canceled, registered for here, not over,
     * and before registration closes.
     *
     * @param  Event  $event  The event.
     * @param  list<EventMeeting>  $meetings  Its meetings, the first first.
     */
    private function takesRegistrations(Event $event, array $meetings): bool
    {
        if ($event->state() !== EventState::Published || $event->registration !== EventRegistration::Here || $this->repository->isOver($meetings)) {
            return false;
        }
        $closesAt = $this->terms->termsOf($event, $meetings)->closesAt;

        return $closesAt !== null && $this->days->now() < $closesAt;
    }

    /**
     * The request each class has waiting, for the classes whose requests the caller may read, as
     * {@see rosterRights()} found them: every one for a role that runs events, and their own classes for an
     * instructor (EVT-11). Read in one statement whatever their number, so a page costs the same.
     *
     * @param  list<int>  $eventKeys  The row keys of the classes the caller is told of.
     * @return array<int, PendingChangeRequest> By the events' row keys; none for an event with none waiting.
     */
    private function pendingChangeRequests(array $eventKeys): array
    {
        $pending = [];
        foreach ($this->changeRequests->pendingOf($eventKeys) as $key => $request) {
            $pending[$key] = new PendingChangeRequest($request->publicId(), $request->type);
        }

        return $pending;
    }

    /**
     * Of the events a caller may ask to move or cancel, those a request would be made at once for now
     * (EVT-11): not canceled, with no meeting started, and with nobody signed up. Asked of those alone, so it is never
     * worked out for an event the caller may make no request for, and in a fixed number of statements for
     * a page however long.
     *
     * @param  list<Event>  $events  The events.
     * @param  array<int, list<EventMeeting>>  $meetings  Their meetings, by their row keys.
     * @param  list<int>  $askers  The row keys of those the caller may ask to move or cancel.
     * @return list<int> The row keys of those a request would be made at once for.
     */
    private function movable(array $events, array $meetings, array $askers): array
    {
        $open = [];
        foreach ($events as $event) {
            if (in_array($event->id, $askers, true) && $event->canceled_at === null && ! $this->repository->hasStarted($meetings[$event->id] ?? [])) {
                $open[] = $event->id;
            }
        }

        return array_values(array_diff($open, $this->signUps->signedUpAt($open)));
    }

    /**
     * The events whose attendance the caller may take, those whose roster they may read, those whose
     * waiting request to move or cancel them they are told of, those they may ask to move or cancel, and
     * those whose people registered they may message, and those whose links they may set (EVT-11), as the permission function answers each: every one for a caller who holds the permission
     * for every event, and otherwise those they teach that the relationship `instructor` reaches now.
     * Asking shows a button and stamps no role as used, and who teaches is found once for all the events
     * and every permission.
     *
     * @param  Caller  $asking  The call.
     * @param  list<Event>  $events  The events.
     * @param  bool  $takers  Whether to ask who may take attendance, who may ask for a change, who may message the people registered and who may set the links, which only a person signed in is told.
     * @return array{0: list<int>, 1: list<int>, 2: list<int>, 3: list<int>, 4: list<int>, 5: list<int>, 6: list<int>} The row keys of those whose attendance they may take, then of those whose roster they may read, then of those whose waiting request they are told of, then of those they may ask to move or cancel, then of those whose people registered they may message, then of those whose links they may set, then of those whose attendance they may submit.
     */
    private function rosterRights(Caller $asking, array $events, bool $takers): array
    {
        $permissions = $takers
            ? [Permission::EventsEventAttendanceEdit, Permission::EventsEventAttendanceMineEdit, Permission::EventsEventSubmitAttendance, Permission::EventsEventMineSubmitAttendance, Permission::EventsEventRosterView, Permission::EventsEventRosterMineView,
                Permission::EventsEventChangeRequestView, Permission::EventsEventChangeRequestMineView, Permission::EventsEventChangeRequestMineCreate,
                Permission::EventsEventMessage, Permission::EventsEventMineMessage, Permission::EventsEventTextEdit, Permission::EventsEventTextMineEdit]
            : [Permission::EventsEventRosterView, Permission::EventsEventRosterMineView, Permission::EventsEventChangeRequestView, Permission::EventsEventChangeRequestMineView];
        $offered = $this->permissions->listGrantedByPermission($asking, $permissions, $events);
        // The events offered by any one of the permissions named: an every-record key or its mine twin.
        $keys = static function (Permission ...$either) use ($offered): array {
            $ids = [];
            foreach ($either as $permission) {
                foreach ($offered[$permission->value] ?? [] as $event) {
                    $ids[$event->id] = $event->id;
                }
            }
            sort($ids);

            return $ids;
        };

        return [
            $takers ? $keys(Permission::EventsEventAttendanceEdit, Permission::EventsEventAttendanceMineEdit) : [],
            $keys(Permission::EventsEventRosterView, Permission::EventsEventRosterMineView),
            $keys(Permission::EventsEventChangeRequestView, Permission::EventsEventChangeRequestMineView),
            $takers ? $keys(Permission::EventsEventChangeRequestMineCreate) : [],
            $takers ? $keys(Permission::EventsEventMessage, Permission::EventsEventMineMessage) : [],
            $takers ? $keys(Permission::EventsEventTextEdit, Permission::EventsEventTextMineEdit) : [],
            $takers ? $keys(Permission::EventsEventSubmitAttendance, Permission::EventsEventMineSubmitAttendance) : [],
        ];
    }

    /**
     * What an event is to the caller, as the registrations part answered it.
     *
     * @param  RegistrationDetail  $detail  Its answer.
     * @param  bool  $mayTakeAttendance  Whether they may take its attendance now.
     * @param  bool  $maySubmitAttendance  Whether they may submit its attendance now.
     * @param  bool  $mayMoveOrCancel  Whether a request of theirs to move or cancel it would be made at once now.
     * @param  bool  $mayMessage  Whether they may send the people registered for it a message now.
     * @param  bool  $maySetLinks  Whether they may set its links now.
     * @param  ?list<CalendarOther>  $others  The other people they may register; null where the answer does not name them.
     */
    private static function getYoursResource(RegistrationDetail $detail, bool $mayTakeAttendance, bool $maySubmitAttendance, bool $mayMoveOrCancel, bool $mayMessage, bool $maySetLinks, ?array $others = null): CalendarYours
    {
        return new CalendarYours(
            $detail->registration,
            $detail->mayRegister,
            $detail->whyNot === null ? null : new CalendarMissing($detail->whyNot->code, $detail->whyNot->message),
            array_map(CalendarToSign::of(...), $detail->toSign),
            $detail->paymentUnderWay,
            $detail->waitlistEntry,
            $mayTakeAttendance,
            $maySubmitAttendance,
            $mayMoveOrCancel,
            $mayMessage,
            $maySetLinks,
            $others,
        );
    }

    /**
     * Whether the caller may send the people registered for an event a message now, or set its links (EVT-11):
     * the permission function offers it for the event, and the event is not canceled, which the act refuses.
     *
     * @param  Event  $event  The event.
     * @param  list<int>  $messagers  The row keys of the events the permission function offers it for, as {@see rosterRights()} answers them.
     */
    private static function mayMessage(Event $event, array $messagers): bool
    {
        return $event->canceled_at === null && in_array($event->id, $messagers, true);
    }

    /**
     * Whether an event is one of a repeating run, read from its own row: a repeat names its run's first
     * event, and that first event keeps the run's recurrence, one that has made no other event yet included.
     *
     * @param  Event  $event  The event.
     */
    private static function inRun(Event $event): bool
    {
        return $event->first_of_run_event_id !== null || $event->recurrence !== null;
    }

    /**
     * What an event asks of a person who comes, in the server's words (decision 19 of the plan): each age
     * line as a short mark ({@see AgeWords}), and the agreements it asks to be signed as one sentence that
     * names them, left out where it asks none.
     *
     * @param  EventRuleSet  $set  What it is and who can come.
     * @param  list<CalendarToSign>  $agreements  What it asks to be signed, in order.
     * @return list<CalendarAsk>
     */
    private function asks(EventRuleSet $set, array $agreements): array
    {
        $asks = [];
        if ($set->whoCanCome->audience === EventAudience::Members) {
            $asks[] = new CalendarAsk(EventAskType::MembersOnly, 'It is for members only.');
        }
        foreach (AgeWords::of($this->ageLines->forEveryBand($set->whoCanCome->ageLines)) as $words) {
            $asks[] = new CalendarAsk(EventAskType::Age, $words);
        }
        $signing = self::agreementsAsk($agreements);
        if ($signing !== null) {
            $asks[] = $signing;
        }

        return $asks;
    }

    /**
     * What an event asks to be signed, as one sentence that names each, in order; null where it asks none. The
     * practice class says it the same way (docs/design.md EVT-48).
     *
     * @param  list<CalendarToSign>  $agreements  What it asks to be signed, in order.
     */
    public static function agreementsAsk(array $agreements): ?CalendarAsk
    {
        if ($agreements === []) {
            return null;
        }
        $titles = array_map(static fn (CalendarToSign $one): string => $one->title, $agreements);
        $last = array_pop($titles);
        $named = $titles === [] ? $last : implode(', ', $titles).' and '.$last;

        return new CalendarAsk(EventAskType::Agreements, "It asks you to sign {$named}. Each is signed once and kept on your profile.");
    }

    /**
     * The day each run of some events ends: the day the last meeting of its last event that is not canceled
     * starts, by the row key of the run's first event, for a run that has a repeat.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, string> By the row key of each run's first event, `Y-m-d`.
     */
    private function runEnds(array $events): array
    {
        $firsts = array_values(array_unique(array_map(static fn (Event $event): int => $event->first_of_run_event_id ?? $event->id, $events)));
        if ($firsts === []) {
            return [];
        }
        $rows = $this->connections->connection()->table('event_meetings')
            ->join('events', 'events.id', '=', 'event_meetings.event_id')
            ->whereNull('events.canceled_at')
            ->whereIn('events.first_of_run_event_id', $firsts)
            ->groupBy('events.first_of_run_event_id')
            ->select(['events.first_of_run_event_id as first', $this->connections->connection()->raw('max(event_meetings.starts_at) as last_start')])
            ->get();
        $lastOfRepeats = [];
        foreach ($rows as $row) {
            /** @var object{first: int, last_start: string} $row */
            $lastOfRepeats[(int) $row->first] = $row->last_start;
        }
        if ($lastOfRepeats === []) {
            return [];
        }
        $ownLast = $this->connections->connection()->table('event_meetings')
            ->join('events', 'events.id', '=', 'event_meetings.event_id')
            ->whereNull('events.canceled_at')
            ->whereIn('events.id', array_keys($lastOfRepeats))
            ->groupBy('events.id')
            ->select(['events.id as first', $this->connections->connection()->raw('max(event_meetings.starts_at) as last_start')])
            ->get();
        foreach ($ownLast as $row) {
            /** @var object{first: int, last_start: string} $row */
            $key = (int) $row->first;
            if (new \DateTimeImmutable($row->last_start) > new \DateTimeImmutable($lastOfRepeats[$key])) {
                $lastOfRepeats[$key] = $row->last_start;
            }
        }

        return array_map(fn (string $start): string => $this->days->dayOf(new \DateTimeImmutable($start)), $lastOfRepeats);
    }
}
