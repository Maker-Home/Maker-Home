<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\Access\UnlockChanges;
use App\Contracts\ActorContext;
use App\Contracts\Events\AreaRepository;
use App\Contracts\Events\CourseInstructorList;
use App\Contracts\Events\CourseRepository;
use App\Contracts\Events\EventCategoryRepository;
use App\Contracts\Events\MeetingAttendance;
use App\Contracts\Events\MeetingRemoval;
use App\Contracts\HookAnnouncer;
use App\Contracts\SettingsReader;
use App\Enums\ActorOrigin;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventState;
use App\Http\Requests\Events\AgreementsAskedFields;
use App\Http\Requests\Events\KeepsMaterialsFeeFields;
use App\Http\Requests\Events\PricingLevelChangeFields;
use App\Models\Events\Event;
use App\Models\Events\EventAccessArea;
use App\Models\Events\EventAccessTool;
use App\Models\Events\EventAgeLine;
use App\Models\Events\EventCategoryLink;
use App\Models\Events\EventMeeting;
use App\Models\Events\EventMeetingArea;
use App\Models\People\Person;
use App\Services\Courses\CourseCertifications;
use App\Services\EventChangeRequests\PendingChangeRequests;
use App\Services\Items\ListedItems;
use App\Support\Api\RequestMemo;
use App\Support\Api\StandardRefusals;
use App\Support\Events\AgeLines;
use App\Support\Events\CourseDetails;
use App\Support\Events\EventAccess;
use App\Support\Events\EventDetails;
use App\Support\Events\EventInput;
use App\Support\Events\EventPictureCopy;
use App\Support\Events\EventPictureRefused;
use App\Support\Events\EventPlace;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\EventRuleSet;
use App\Support\Events\EventSchedule;
use App\Support\Events\EventTermsSettings;
use App\Support\Events\GuestRule;
use App\Support\Events\MeetingArea;
use App\Support\Events\MeetingInput;
use App\Support\Events\MeetingSpan;
use App\Support\Events\PlannedMeeting;
use App\Support\Events\PricingLevelDetails;
use App\Support\Events\PricingLevelInput;
use App\Support\Events\Spans;
use App\Support\Events\WhoCanCome;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The events and their meetings (docs/design.md EVT-1, EVT-5, EVT-8, EVT-12, EVT-15, EVT-25, EVT-26,
 * EVT-28, EVT-29, AGE-4, AGR-4): the one place an event is made, changed, given its times and place,
 * published and canceled, and found. Who may do so is the permission function's; each change is audited.
 *
 * An event is made a draft, or a private event. What the call leaves out is filled from a previous event
 * where one is named, and a general event begins with a copy of that event's picture ({@see EventPictures});
 * a class's picture is its course's, so a class copies none, and a draft given a course loses its own. A class's title, text, categories, who can come, whether agreements are asked, its prices, its
 * materials fee, its length and its seats are its course's and are never written on it: a call that sends
 * one for a class is refused with `setOnTheCourse`, and they are read from the course at each moment
 * ({@see EventRules}), so a change on the course holds for every class of it at once, until the class is
 * over or canceled and keeps what it ran at ({@see ClassRecords}), which nothing here changes. A general event
 * states its own; a draft given a course drops them, and a draft made general takes its course's as its
 * own where the call sends none. A meeting sent with no end ends its event's length after its start: a
 * general event's own, a class's course's as it is at that moment. An event's course is named
 * when it is made and changes only while it is not published. Its facts are kept consistent with how a
 * person comes ({@see EventDetails::settled()}). A new event names no retired area, category or course; a
 * change keeps one the event names already. An event given a course, or another course, while anyone named
 * on it is not on that course's list of instructors is refused, so a class's instructors are always from
 * its course's list (CERT-11).
 *
 * What its registrations open (EVT-34) is taken when it is made: a previous event's where one is named, else
 * a class's course's usual arrangement, else what a new arrangement starts with, and a repeat takes its
 * event's (R392, R412). It is then the event's own, changed only by {@see setAccess()}, and a later change
 * on the course changes no event. Its places come here found and reached by the caller; nothing here
 * decides who may enter.
 *
 * An event in areas names its areas on each meeting, one or more, in order, each held for the whole
 * meeting or for a part of it ({@see EventMeetingArea}); its calendar place is the first area of its first
 * meeting, worked out at each read. Every meeting of every event that is not canceled holds its areas, each
 * for its part, a draft's and a private event's too (R396). Two events in one area at the same time are a
 * double booking, warned of and never refused: a save that would overlap, in an area it names, another
 * event's span in that same area is answered `areaClash`, naming the other event and its time, and saves
 * nothing, unless the caller says to save it anyway, when it is saved as it is and the double booking
 * stands. The check is {@see Spans}, made under a lock on each area's row taken in row-key order, so of
 * two saves at once one waits for the other and then sees it. Two events clash only where they name the
 * same area: one in a shop does not hold the building it is in, nor one in the building a shop inside it.
 * Two spans that only touch do not clash, and the spans of one save never clash with each other, so an area
 * named twice on a meeting, or two overlapping parts, are saved as named. An event online or elsewhere
 * holds no area.
 *
 * Its state is worked out from its moments ({@see Event::state()}). A published event is never taken back
 * or made private: it is canceled, with a reason. A move after publishing keeps its moment and its reason.
 * The hooks `event.published`, `event.changed`, with the fields that changed, and `event.canceled` are
 * announced for a published event alone, in the transaction that made the change.
 *
 * An import run brings an event through {@see bring()} alone (MIG-6): the checks of a new event, and of
 * publishing it where it is brought published, made with its instructors and the import's own published
 * state whether its meetings are over or not. Its work is the import's, so nothing is announced for it (MIG-22).
 */
final readonly class EventRepository
{
    /** The fewest and most categories an event names. */
    public const int MOST_CATEGORIES = 8;

    /** The key of what publishing a class with nobody teaching it lacks, as the event's instructors are named (EVT-18). */
    public const string INSTRUCTORS = 'instructors';

    /** What publishing a class with nobody teaching it lacks, in the words a person reads (EVT-18). */
    public const string NEEDS_INSTRUCTOR = 'It needs an instructor.';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  AreaRepository  $areas  The areas events are held in, and the lock on one.
     * @param  EventCategoryRepository  $categories  The categories.
     * @param  CourseRepository  $courses  The courses.
     * @param  AgeLineCheck  $ageLines  Checks age lines against the bands.
     * @param  HookAnnouncer  $hooks  Announces a published event's changes.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  EventDays  $days  The time now, and a moment's day and time where the organization is.
     * @param  EventRules  $rules  What an event is and who can come, a class's from its course.
     * @param  ClassRecords  $records  Records what a class ran at when it is canceled.
     * @param  CourseCertifications  $certifications  Whether a class's course requires a certification, which takes away its guests.
     * @param  EventInstructors  $instructors  Who is named on an event given another course, and names who teaches an event brought.
     * @param  CourseInstructorList  $courseInstructors  Who is on that course's list of instructors.
     * @param  MeetingAttendance  $attendance  Which meetings hold attendance, so none of them is removed.
     * @param  PendingChangeRequests  $changeRequests  Withdraws an instructor's request waiting on an event moved or canceled.
     * @param  MeetingRemoval  $removal  Removes what is recorded of a meeting before the meeting is removed or given another start.
     * @param  EventPictures  $pictures  Copies a previous event's picture to the event started from it.
     * @param  ActorContext  $actors  Who acts, since only an import run brings an event.
     * @param  RequestMemo  $memo  Keeps each event's meetings for a request that only reads, so the answer and the checks of registering read them once.
     * @param  PricingLevels  $levels  A general event's pricing levels.
     * @param  ListedItems  $items  The Store items a general event lists.
     * @param  UnlockChanges  $unlockChanges  Tells the access part of the places an event's change unlocks or locks.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private AreaRepository $areas,
        private EventCategoryRepository $categories,
        private CourseRepository $courses,
        private AgeLineCheck $ageLines,
        private HookAnnouncer $hooks,
        private SettingsReader $settings,
        private EventDays $days,
        private EventRules $rules,
        private ClassRecords $records,
        private CourseCertifications $certifications,
        private EventInstructors $instructors,
        private CourseInstructorList $courseInstructors,
        private MeetingAttendance $attendance,
        private PendingChangeRequests $changeRequests,
        private MeetingRemoval $removal,
        private EventPictures $pictures,
        private ActorContext $actors,
        private RequestMemo $memo,
        private PricingLevels $levels,
        private ListedItems $items,
        private UnlockChanges $unlockChanges,
    ) {}

    /**
     * Make an event: a draft, or a private event.
     *
     * @param  EventInput  $input  Its facts as sent.
     * @param  ?Event  $from  A previous event it starts from, as the step that resolves input ids found it; null for none.
     * @param  ?EventPlaceInput  $place  Where it is; null to take the previous event's, or none.
     * @param  list<MeetingInput>  $meetings  Its meetings; none for none yet.
     * @param  bool  $allowDoubleBooking  Whether a meeting at a time its area is held is saved all the same.
     * @param  ?\Closure(): bool  $readsEveryEvent  For a double booking, whether the person who saves may read every event, asked only where the other event is one they may not otherwise read; null to name every event, for an admin's own operations.
     * @param  ?EventAccess  $access  What its registrations open, its places found and reached; null for its course's, the previous event's, else what a new arrangement starts with.
     * @return Event|Refusal A refusal: `unknownReference` naming the field for a previous event, a
     *                       category, a course or a meeting's area that is not on record or is retired;
     *                       `currencyRefused` naming the price of a level in another currency than
     *                       the organization's; `invalidArgument` naming a level's name missing where there
     *                       are several, or given twice; `ageBandUnknown` naming `whoCanCome.ageLines`;
     *                       `setOnTheCourse` naming each fact of its course sent for a class; `invalidArgument`
     *                       naming the field for a general event with no title or no category, a meeting
     *                       with no end and nothing to take it from, meetings that overlap, a meeting of
     *                       an event in areas that names none, or of another place that names one, or a
     *                       part of a meeting outside it; `areaClash` for a meeting at a time an area it
     *                       names is held, unless a double booking is allowed;
     *                       `unavailable` where the previous event's picture cannot be read or kept again
     *                       now.
     */
    public function create(EventInput $input, ?Event $from, ?EventPlaceInput $place, array $meetings, bool $allowDoubleBooking = false, ?\Closure $readsEveryEvent = null, ?EventAccess $access = null): Event|Refusal
    {
        $base = $from !== null ? $this->startedFrom($from) : $this->blank();
        if ($input->has('courseId') && $input->courseId !== null) {
            $course = $this->courses->find($input->courseId);
            if ($course === null || $course->retired) {
                return self::unknown('courseId', 'No course in use has that id.');
            }
            // An event started from another keeps the terms it copies (EVT-15); a new class starts from its course's.
            $base = self::fromCourse($base, $course, $from === null);
            $access ??= $from === null ? $course->access : null;
        }
        $access ??= $from !== null ? $this->accessOf([$from])[$from->id] : EventAccess::starting();
        $facts = $this->applied($base, $input, null);
        if ($facts instanceof Refusal) {
            return $facts;
        }
        $kept = $from !== null && ! $input->has('categoryIds') ? $this->refusalOfRetired($facts) : null;
        if ($kept !== null) {
            return $kept;
        }
        $this->holdNamedAreas($meetings);
        $resolvedPlace = $place !== null ? self::placeOf($place) : ($from !== null ? self::storedPlace($from) : null);
        $class = $facts->courseKey === null ? null : ($this->courses->getByKeys([$facts->courseKey])[$facts->courseKey] ?? null);
        $spans = $this->spansOf($meetings, $class === null ? $facts->lengthSeconds : $class->lengthSeconds, $class !== null);
        if ($spans instanceof Refusal) {
            return $spans;
        }
        $planned = $this->plannedOf($spans, $meetings, $resolvedPlace?->type, []);
        if ($planned instanceof Refusal) {
            return $planned;
        }
        // The previous event's picture is read once, before the change, and kept again as the new event's
        // own; a class has none of its own, since its picture is its course's.
        $picture = $from === null || $facts->courseKey !== null ? null : $this->pictures->copyOf($from);
        if ($picture instanceof Refusal) {
            return $picture;
        }
        // The Store items it lists, where sent; a class is sent none, as its course's other facts (EVT-45).
        $items = $input->has(ListedItems::FIELD) ? $this->items->checked($input->itemIds ?? []) : null;
        if ($items instanceof Refusal) {
            return $items;
        }

        try {
            return $this->connections->connection()->transaction(function () use ($facts, $resolvedPlace, $planned, $access, $allowDoubleBooking, $readsEveryEvent, $picture, $items, $from): Event|Refusal {
                $clash = $this->areaClashes(PlannedMeeting::wantedByArea($planned), [], 'meetings', $readsEveryEvent);
                if ($clash !== null && ! $allowDoubleBooking) {
                    return $clash;
                }
                $made = $this->make($facts, $resolvedPlace, $planned, null, false, $access);
                if ($picture instanceof EventPictureCopy) {
                    $this->pictures->giveCopy($made, $picture);
                }
                if ($items !== null) {
                    $this->items->setOnEvent($made, $items);
                } elseif ($from !== null) {
                    $this->items->copyTo($from, [$made]);
                }

                return $made;
            });
        } catch (EventPictureRefused $refused) {
            return $refused->refusal instanceof Refusal ? $refused->refusal : $refused->refusal->refusal();
        }
    }

    /**
     * Bring an event from an import source (MIG-6): made as {@see create()} makes one with no previous
     * event, through {@see make()}, with the people who teach it named by the instructors part's own
     * writer ({@see EventInstructors::set()}), which sends nothing, in the same transaction, and published
     * at once where it is brought published, a general event or a class, whether its meetings are over or
     * not, since an event of the past is the history its registrations are brought to. One brought
     * published is held to what publishing asks of it ({@see lacksToPublish()}), a class's instructor
     * among it, so a class is published only with someone named to teach it (EVT-18). A refusal of any
     * step writes nothing. A class takes its course's access, but one brought published keeps no door
     * unlocked (EVT-39). Only an import run brings one.
     *
     * @param  EventInput  $input  Its facts as the import gives them.
     * @param  EventPlaceInput  $place  Where it is.
     * @param  list<MeetingInput>  $meetings  Its meetings.
     * @param  bool  $published  Whether it is brought published; a draft otherwise.
     * @param  list<Person>  $instructors  Who teaches it, each once, eight at most; for a class, people on its course's list of instructors; none for nobody.
     * @return Event|Refusal A refusal as {@see create()} gives one for its facts, place and meetings,
     *                       `eventIncomplete`, as {@see publish()} gives it, for one brought published
     *                       that lacks what publishing it needs, or one {@see EventInstructors::set()}
     *                       gives for its instructors.
     *
     * @throws \LogicException When anyone but an import run acts.
     */
    public function bring(EventInput $input, EventPlaceInput $place, array $meetings, bool $published, array $instructors = []): Event|Refusal
    {
        if ($this->actors->current()?->origin !== ActorOrigin::Import) {
            throw new \LogicException('Only an import run brings an event.');
        }
        $base = $this->blank();
        $access = EventAccess::starting();
        $course = null;
        if ($input->has('courseId') && $input->courseId !== null) {
            $course = $this->courses->find($input->courseId);
            if ($course === null || $course->retired) {
                return self::unknown('courseId', 'No course in use has that id.');
            }
            $base = self::fromCourse($base, $course);
            // A class brought published takes no door kept unlocked, so an import never unlocks one (EVT-39).
            $access = $published ? $course->access->withoutUnlocks() : $course->access;
        }
        $facts = $this->applied($base, $input, null);
        if ($facts instanceof Refusal) {
            return $facts;
        }
        $resolvedPlace = self::placeOf($place);
        $spans = $this->spansOf($meetings, $course === null ? $facts->lengthSeconds : $course->lengthSeconds, $course !== null);
        if ($spans instanceof Refusal) {
            return $spans;
        }
        $planned = $this->plannedOf($spans, $meetings, $resolvedPlace->type, []);
        if ($planned instanceof Refusal) {
            return $planned;
        }
        if ($published) {
            $missing = self::lacksToPublish(
                $spans !== [],
                true,
                $course === null || $instructors !== [],
                $facts->registration,
                $course === null ? ($facts->whoCanCome->audience ?? EventAudience::Everyone) : $course->whoCanCome->audience,
                $course === null ? $facts->pricingLevels : array_values(array_filter($course->pricingLevels, static fn (PricingLevelDetails $level): bool => ! $level->retired)),
                $course !== null,
            );
            if ($missing !== []) {
                return self::incomplete($missing);
            }
        }

        $connection = $this->connections->connection();
        $connection->beginTransaction();
        try {
            $made = $this->make($facts, $resolvedPlace, $planned, null, $published, $access);
            $named = $instructors === [] ? true : $this->instructors->set($made, $instructors);
            if ($named instanceof Refusal) {
                $connection->rollBack();

                return $named;
            }
            $connection->commit();
        } catch (\Throwable $thrown) {
            $connection->rollBack();

            throw $thrown;
        }

        return $made;
    }

    /**
     * Change an event's details: everything but its times and its place. A change that changes nothing writes
     * nothing.
     *
     * @param  Event  $event  The event; it is given the stored values after the change.
     * @param  EventInput  $input  What changes.
     * @param  ?\Closure(Person): bool  $reaches  Whether the caller reaches a person, for the words of a
     *                                            refusal that names who is not on a course's list; null to
     *                                            name nobody.
     * @return Event|Refusal A refusal: `eventCanceled` for a canceled event; `privateNotPublished` for a
     *                       published event made private; `courseFixed` for a published event, or a class
     *                       that keeps what it ran at, given another course; `notCourseInstructor` naming
     *                       `courseId` for an event given a course while a person named on it is not on that
     *                       course's list of instructors; and those of {@see create()} for its facts.
     */
    public function change(Event $event, EventInput $input, ?\Closure $reaches = null): Event|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($event, $input, $reaches): Event|Refusal {
            $locked = self::lock($event);
            if ($locked->canceled_at !== null) {
                return self::canceled();
            }
            if ($input->private === true && $locked->published_at !== null) {
                return self::privateNotPublished('A published event is never made private: cancel it instead.', 'private');
            }
            $before = $this->getDetails($locked);
            $after = $this->applied($before, $input, $before, $locked);
            if ($after instanceof Refusal) {
                return $after;
            }
            $notListed = $after->courseKey !== null && $after->courseKey !== $before->courseKey ? $this->notOnCourseList($locked, $after->courseKey, $reaches) : null;
            if ($notListed !== null) {
                return $notListed;
            }
            $items = $input->has(ListedItems::FIELD) ? $this->items->checked($input->itemIds ?? []) : null;
            if ($items instanceof Refusal) {
                return $items;
            }
            $changed = self::changedFields($before, $after);
            if ($after->courseKey !== null && $after->courseKey !== $before->courseKey) {
                // A draft given a course is a class, whose picture and Store items are its course's: its own go.
                $this->pictures->dropOf($locked);
                $this->items->dropOf($locked);
            }
            if ($items !== null) {
                $this->items->setOnEvent($locked, $items);
            }
            if ($changed !== []) {
                $this->writeDetails($locked, $after);
                $locked->save();
                $this->writeTies($locked, $after);
                if ($locked->state() === EventState::Published) {
                    $this->hooks->announce(HookName::EventChanged, ['eventId' => $locked->public_id], $changed);
                }
            }
            $event->setRawAttributes($locked->getAttributes(), true);

            return $event;
        });
    }

    /**
     * The refusal of an event given a course while someone named on it is not on that course's list of
     * instructors (CERT-11, EVT-11); null where everyone named is on it. The words name each such person
     * only where the caller reaches every one of them, and otherwise say only that one is not.
     *
     * @param  Event  $event  The event, locked, so nobody is named on it meanwhile.
     * @param  int  $courseKey  The row key of the course it is given.
     * @param  ?\Closure(Person): bool  $reaches  Whether the caller reaches a person; null for nobody.
     */
    private function notOnCourseList(Event $event, int $courseKey, ?\Closure $reaches): ?Refusal
    {
        $named = $this->instructors->of([$event])[$event->id] ?? [];
        if ($named === []) {
            return null;
        }
        $on = $this->courseInstructors->listInstructors($courseKey, array_map(static fn (Person $person): int => $person->id, $named));
        $off = array_values(array_filter($named, static fn (Person $person): bool => ! in_array($person->id, $on, true)));
        if ($off === []) {
            return null;
        }
        $course = $this->courses->getByKeys([$courseKey])[$courseKey] ?? throw new \LogicException('A course given to an event is on record.');
        $reachesAll = $reaches !== null && array_filter($off, static fn (Person $person): bool => ! $reaches($person)) === [];
        $names = array_map(static fn (Person $person): string => $person->display_name, $off);
        $last = array_pop($names);
        $message = match (true) {
            ! $reachesAll => "An instructor of this event is not an instructor of {$course->name}.",
            $names === [] => "{$last} is not an instructor of {$course->name}.",
            default => implode(', ', $names)." and {$last} are not instructors of {$course->name}.",
        };

        return new Refusal(RefusalCode::NotCourseInstructor, $message, 'A person named on the event is not on the list of instructors of the course it is given.', ['courseId' => "Every instructor of the event must be an instructor of {$course->name}."]);
    }

    /**
     * Give an event its times and its place: the one writer of either. A meeting sent with the id of one the
     * event has moves that one, keeping its row; one sent with no id is new; one the event has that is not
     * sent is removed, unless it holds attendance: a check-in or a no-show mark keeps it where it is, so
     * such a meeting is neither removed nor moved. A published event moved keeps the moment and the reason.
     *
     * @param  Event  $event  The event; it is given the stored values after the change.
     * @param  EventSchedule  $schedule  Its meetings, place and reason.
     * @param  bool  $allowDoubleBooking  Whether a meeting at a time its area is held is saved all the same.
     * @param  ?\Closure(): bool  $readsEveryEvent  For a double booking, whether the person who moves it may read every event, asked only where the other event is one they may not otherwise read; null to name every event, for an admin's own operations.
     * @return Event|Refusal A refusal: `eventCanceled`; `eventEnded` for an event that is over;
     *                       `invalidArgument` naming `reason` for a published event moved with none, or a
     *                       meeting or a meeting's area at fault; `unknownReference` naming a meeting's
     *                       area, not retired or held by that meeting already, or a meeting the event
     *                       does not have; `meetingHasAttendance` naming a meeting not sent, or sent
     *                       with another start or end, that holds attendance; `areaClash`, unless a
     *                       double booking is allowed.
     */
    public function schedule(Event $event, EventSchedule $schedule, bool $allowDoubleBooking = false, ?\Closure $readsEveryEvent = null): Event|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($event, $schedule, $allowDoubleBooking, $readsEveryEvent): Event|Refusal {
            $locked = self::lock($event);
            $this->holdNamedAreas($schedule->meetings);
            $checked = $this->checkedSchedule($locked, $schedule);
            if ($checked instanceof Refusal) {
                return $checked;
            }
            [$place, $spans, $byId, $published, $planned] = $checked;
            $clash = $this->areaClashes(PlannedMeeting::wantedByArea($planned), [$locked->id], 'meetings', $readsEveryEvent);
            if ($clash !== null && ! $allowDoubleBooking) {
                return $clash;
            }
            $changed = [];
            $firstArea = $this->firstAreasOf([$locked])[$locked->id] ?? null;
            if (! $place->sameAs(self::storedPlace($locked)) || $firstArea !== ($planned[0]->areas[0]->areaKey ?? null)) {
                $changed[] = 'place';
            }
            if ($this->writeMeetings($locked, $spans, $planned, $byId)) {
                $changed[] = 'meetings';
            }
            if (in_array('place', $changed, true)) {
                self::writePlace($locked, $place);
            }
            if ($changed !== [] && $published) {
                $locked->moved_at = CarbonImmutable::instance($this->days->now());
                $locked->move_reason = $schedule->reason;
            }
            if ($locked->isDirty()) {
                $locked->save();
            }
            if ($changed !== []) {
                // A request of its instructor's waiting on it is moot once it is moved (EVT-11).
                $this->changeRequests->withdrawOf($locked);
            }
            if ($changed !== [] && $published) {
                $this->hooks->announce(HookName::EventChanged, ['eventId' => $locked->public_id], $changed);
            }
            if (in_array('meetings', $changed, true)) {
                $this->unlocksChanged($this->accessOf([$locked])[$locked->id]);
            }
            $event->setRawAttributes($locked->getAttributes(), true);

            return $event;
        });
    }

    /**
     * Whether an event could be given some times and a place, and whether that would change anything, as
     * {@see schedule()} judges it, with nothing written and nothing locked: for a request to move a class,
     * which is asked of an admin to make (EVT-11). A double booking is not asked, since it is the admin's
     * to see when the move is made.
     *
     * @param  Event  $event  The event.
     * @param  EventSchedule  $schedule  Its meetings, place and reason as they would stand.
     * @return array{0: bool, 1: array<int, MeetingSpan>}|Refusal Whether it would change its meetings, their
     *                                                            areas or its place, and each meeting's start and
     *                                                            end by its index as sent, an end left out worked
     *                                                            out from the event's length as it is now; a
     *                                                            refusal as {@see schedule()} gives one, but
     *                                                            `areaClash`.
     */
    public function wouldSchedule(Event $event, EventSchedule $schedule): array|Refusal
    {
        $stored = Event::query()->whereKey($event->id)->firstOrFail();
        $checked = $this->checkedSchedule($stored, $schedule);
        if ($checked instanceof Refusal) {
            return $checked;
        }
        [$place, $spans, $byId, , $planned] = $checked;
        $byIndex = [];
        foreach ($spans as [$input, $span]) {
            $byIndex[(int) array_search($input, $schedule->meetings, true)] = $span;
        }
        ksort($byIndex);
        if (! $place->sameAs(self::storedPlace($stored)) || count($spans) !== count($byId)) {
            return [true, $byIndex];
        }
        $areas = $this->meetingAreasOf([$stored]);
        foreach ($spans as $position => [$input, $span]) {
            $meeting = $input->id === null ? null : $byId[$input->id];
            if ($meeting === null || ! $meeting->starts_at->equalTo(CarbonImmutable::instance($span->start)) || ! $meeting->ends_at->equalTo(CarbonImmutable::instance($span->end)) || ! self::sameAreas($areas[$meeting->id] ?? [], $planned[$position]->areas)) {
                return [true, $byIndex];
            }
        }

        return [false, $byIndex];
    }

    /**
     * The checks of giving an event its times and its place that come before its areas are asked: one
     * canceled or over, a published one moved with no reason, a meeting the event does not have or sent
     * twice, a meeting that holds attendance left out or sent with another start or end, meetings at fault,
     * and a meeting's areas at fault or not on record. Giving the class its meetings, asking for a move and
     * approving one all ask these, so each refuses alike.
     *
     * @param  Event  $event  The event as it is stored.
     * @param  EventSchedule  $schedule  Its meetings, place and reason.
     * @return array{0: EventPlace, 1: list<array{0: MeetingInput, 1: MeetingSpan}>, 2: array<string, EventMeeting>, 3: bool, 4: list<PlannedMeeting>}|Refusal The place, the meetings with their ends in order of their starts, the meetings it has by public id, whether it is published, and the meetings with their areas in the same order; or a refusal as schedule() gives one.
     */
    private function checkedSchedule(Event $event, EventSchedule $schedule): array|Refusal
    {
        if ($event->canceled_at !== null) {
            return self::canceled();
        }
        $existing = $this->meetingsOf([$event])[$event->id] ?? [];
        if ($this->isOver($existing)) {
            return self::ended();
        }
        $published = $event->state() === EventState::Published;
        if ($published && $schedule->reason === null) {
            return StandardRefusals::invalidArgument(['reason' => 'A published event says why it moves.']);
        }
        $place = self::placeOf($schedule->place);
        $byId = [];
        foreach ($existing as $meeting) {
            $byId[$meeting->public_id] = $meeting;
        }
        foreach ($schedule->meetings as $index => $meeting) {
            if ($meeting->id !== null && ! isset($byId[$meeting->id])) {
                return self::unknown("meetings.{$index}.id", 'This event has no meeting with that id.');
            }
        }
        $ids = array_values(array_filter(array_map(static fn (MeetingInput $meeting): ?string => $meeting->id, $schedule->meetings), static fn (?string $id): bool => $id !== null));
        if (count($ids) !== count(array_unique($ids))) {
            return StandardRefusals::invalidArgument(['meetings' => 'A meeting is sent once.']);
        }
        $dropped = array_values(array_filter($existing, static fn (EventMeeting $meeting): bool => ! in_array($meeting->public_id, $ids, true)));
        $held = $this->attendance->listWithAttendance(array_map(static fn (EventMeeting $meeting): int => $meeting->id, $dropped));
        if ($held !== []) {
            $kept = array_values(array_filter($dropped, static fn (EventMeeting $meeting): bool => $meeting->id === $held[0]))[0];
            $day = $this->days->local($kept->starts_at)->format('l, F j, g:i a');

            return new Refusal(
                RefusalCode::MeetingHasAttendance,
                "The meeting of {$day} has people checked in or marked no-shows, so it is not removed. Send it again to keep it.",
                "Meeting {$kept->public_id} holds attendance and is not in the meetings sent.",
                ['meetings' => "The meeting of {$day} holds attendance and stays."],
            );
        }
        $spans = $this->spansOf($schedule->meetings, $this->rules->one($event)->lengthSeconds, $event->course_id !== null);
        if ($spans instanceof Refusal) {
            return $spans;
        }
        $moved = [];
        foreach ($spans as [$input, $span]) {
            $stored = $input->id === null ? null : $byId[$input->id];
            if ($stored !== null && (! $stored->starts_at->equalTo(CarbonImmutable::instance($span->start)) || ! $stored->ends_at->equalTo(CarbonImmutable::instance($span->end)))) {
                $moved[$stored->id] = [$stored, (int) array_search($input, $schedule->meetings, true)];
            }
        }
        $areas = $this->meetingAreasOf([$event]);
        $held = [];
        foreach ($byId as $id => $meeting) {
            $held[$id] = array_map(static fn (MeetingArea $area): int => $area->areaKey, $areas[$meeting->id] ?? []);
        }
        $planned = $this->plannedOf($spans, $schedule->meetings, $place->type, $held);
        if ($planned instanceof Refusal) {
            return $planned;
        }
        $heldMoved = $this->attendance->listWithAttendance(array_keys($moved));
        if ($heldMoved !== []) {
            [$kept, $index] = $moved[$heldMoved[0]];
            $day = $this->days->local($kept->starts_at)->format('l, F j, g:i a');

            return new Refusal(
                RefusalCode::MeetingHasAttendance,
                "The meeting of {$day} has people checked in or marked no-shows, so its time is not changed. Send it again with its own start and end.",
                "Meeting {$kept->public_id} holds attendance and is sent with another start or end.",
                ["meetings.{$index}" => "The meeting of {$day} holds attendance and keeps its time."],
            );
        }

        return [$place, $spans, $byId, $published, $planned];
    }

    /**
     * Set what an event's registrations open, whole: its areas, its tools with whether each waits for an
     * instructor, the window around each meeting and whether an outside door waits. A setting that changes
     * nothing writes nothing.
     *
     * @param  Event  $event  The event; it is given the stored values after the change.
     * @param  EventAccess  $access  What they open from now, its places found and reached.
     * @param  ?\Closure(EventAccess, EventAccess): (EventAccess|Refusal)  $keep  What the event is given, from its
     *                                                                            own arrangement read under its lock
     *                                                                            and `$access` (the places its caller
     *                                                                            may not see kept as they stand), or
     *                                                                            its refusal; null to give it `$access`.
     * @return Event|Refusal A refusal with code `eventCanceled` for a canceled event, or the one `$keep` gives.
     */
    public function setAccess(Event $event, EventAccess $access, ?\Closure $keep = null): Event|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($event, $access, $keep): Event|Refusal {
            $locked = self::lock($event);
            if ($locked->canceled_at !== null) {
                return self::canceled();
            }
            $own = $this->accessOf([$locked])[$locked->id];
            $access = $keep === null ? $access : $keep($own, $access);
            if ($access instanceof Refusal) {
                return $access;
            }
            if (! $access->sameAs($own)) {
                self::writeAccess($locked, $access);
                if ($locked->isDirty()) {
                    $locked->save();
                }
                $this->writeAccessPlaces($locked, $access);
                $this->unlocksChanged($own, $access);
            }
            $event->setRawAttributes($locked->getAttributes(), true);

            return $event;
        });
    }

    /**
     * What some events' registrations open: their places read in two statements for all of them.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, EventAccess> By the events' row keys.
     */
    public function accessOf(array $events): array
    {
        $areas = [];
        $tools = [];
        foreach ($events as $event) {
            $areas[$event->id] = [];
            $tools[$event->id] = [];
        }
        if ($areas === []) {
            return [];
        }
        $unlocks = [];
        foreach (EventAccessArea::query()->whereIn('event_id', array_keys($areas))->orderBy('id')->get()->all() as $row) {
            $areas[$row->event_id][] = $row->area_id;
            if ($row->unlock_seconds !== null) {
                $unlocks[$row->event_id][$row->area_id] = $row->unlock_seconds;
            }
        }
        $toolUnlocks = [];
        foreach (EventAccessTool::query()->whereIn('event_id', array_keys($tools))->orderBy('id')->get()->all() as $row) {
            $tools[$row->event_id][$row->tool_id] = $row->instructor_first;
            if ($row->unlock_seconds !== null) {
                $toolUnlocks[$row->event_id][$row->tool_id] = $row->unlock_seconds;
            }
        }
        $access = [];
        foreach ($events as $event) {
            $access[$event->id] = new EventAccess($areas[$event->id], $tools[$event->id], $event->access_starts_before_seconds, $event->access_ends_after_seconds, $event->instructor_first_at_outside_doors, $unlocks[$event->id] ?? [], $toolUnlocks[$event->id] ?? []);
        }

        return $access;
    }

    /**
     * Publish an event. One published already is answered as it stands, and nothing is announced again.
     *
     * @param  Event  $event  The event; it is given the stored values after the change.
     * @return Event|Refusal A refusal: `eventCanceled`; `privateNotPublished` for a private event;
     *                       `eventEnded` for an event whose every meeting has ended; `eventIncomplete`
     *                       naming each thing missing: a meeting, a place, for a class an instructor
     *                       (EVT-18), and where a person registers here, a member's price and, unless
     *                       it is for members, a nonmember's, read as {@see EventRules} reads them, a
     *                       class's from its course.
     */
    public function publish(Event $event): Event|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($event): Event|Refusal {
            $locked = self::lock($event);
            $state = $locked->state();
            if ($state === EventState::Canceled) {
                return self::canceled();
            }
            if ($state === EventState::Private) {
                return self::privateNotPublished('A private event is never published.', 'private');
            }
            if ($state === EventState::Draft) {
                $meetings = $this->meetingsOf([$locked])[$locked->id] ?? [];
                if ($meetings !== [] && $this->isOver($meetings)) {
                    return self::ended();
                }
                $rules = $this->rules->one($locked);
                $taught = $locked->course_id === null || ($this->instructors->of([$locked])[$locked->id] ?? []) !== [];
                $missing = self::lacksToPublish($meetings !== [], $locked->place_type !== null, $taught, $locked->registration, $rules->whoCanCome->audience, $rules->offered(), $locked->course_id !== null);
                if ($missing !== []) {
                    return self::incomplete($missing);
                }
                $locked->published_at = CarbonImmutable::instance($this->days->now());
                $locked->save();
                $this->hooks->announce(HookName::EventPublished, ['eventId' => $locked->public_id]);
                $this->unlocksChanged($this->accessOf([$locked])[$locked->id]);
            }
            $event->setRawAttributes($locked->getAttributes(), true);

            return $event;
        });
    }

    /**
     * What an event lacks that publishing it needs, by the field each is about, in the words a person
     * reads: a meeting, a place, for a class an instructor (EVT-18), and where a person registers here, for
     * each pricing level offered a member's price and, unless it is for members, a nonmember's. An event as it would stand is asked too, as an
     * import asks it before it changes a published event still to come.
     *
     * @param  bool  $hasMeetings  Whether it has a meeting.
     * @param  bool  $hasPlace  Whether it has a place.
     * @param  bool  $taught  Whether someone teaches it, as a class needs; true for a general event.
     * @param  EventRegistration  $registration  How a person comes.
     * @param  EventAudience  $audience  Who it is for: a class's course's.
     * @param  list<PricingLevelDetails|PricingLevelInput>  $levels  The pricing levels offered, in order: a class's course's.
     * @param  bool  $class  Whether it is a class, whose prices are set on its course.
     * @return array<string, string>
     */
    public static function lacksToPublish(bool $hasMeetings, bool $hasPlace, bool $taught, EventRegistration $registration, EventAudience $audience, array $levels, bool $class): array
    {
        $missing = [];
        if (! $hasMeetings) {
            $missing['meetings'] = 'It needs a meeting.';
        }
        if (! $hasPlace) {
            $missing['place'] = 'It needs a place.';
        }
        if (! $taught) {
            $missing[self::INSTRUCTORS] = self::NEEDS_INSTRUCTOR;
        }
        $onTheCourse = $class ? ' Set it on the course.' : '';
        foreach ($registration === EventRegistration::Here ? $levels : [] as $place => $level) {
            $field = PricingLevels::FIELD.'.'.$place;
            if ($level->memberPrice === null) {
                $missing[$field.'.memberPrice'] = 'People register here, so it needs a member\'s price, zero where it is free.'.$onTheCourse;
            }
            if ($audience === EventAudience::Everyone && $level->nonmemberPrice === null) {
                $missing[$field.'.nonmemberPrice'] = 'It is for everyone and people register here, so it needs a nonmember\'s price, zero where it is free.'.$onTheCourse;
            }
        }

        return $missing;
    }

    /**
     * The refusal of publishing an event that lacks what publishing it needs.
     *
     * @param  array<string, string>  $missing  What it lacks, by field, in the words a person reads.
     */
    public static function incomplete(array $missing): Refusal
    {
        return new Refusal(RefusalCode::EventIncomplete, 'This event lacks what publishing it needs.', 'The event lacks '.implode(', ', array_keys($missing)).'.', $missing);
    }

    /**
     * Cancel an event, with a reason: it frees its area, and a published one stays on the calendar,
     * marked, until it is over. A class records what it ran at, in the same transaction
     * ({@see ClassRecords}). One canceled already is answered as it stands.
     *
     * @param  Event  $event  The event; it is given the stored values after the change.
     * @param  string  $reason  Why, as people will read it.
     * @return Event|Refusal A refusal with code `eventEnded` for an event that is over.
     */
    public function cancel(Event $event, string $reason): Event|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($event, $reason): Event|Refusal {
            $locked = self::lock($event);
            if ($locked->canceled_at === null) {
                if ($this->isOver($this->meetingsOf([$locked])[$locked->id] ?? [])) {
                    return self::ended();
                }
                $published = $locked->state() === EventState::Published;
                $locked->canceled_at = CarbonImmutable::instance($this->days->now());
                $locked->cancel_reason = $reason;
                if ($locked->course_id === null) {
                    $locked->save();
                } else {
                    $this->records->record($locked, $this->courses->getByKeys([$locked->course_id])[$locked->course_id] ?? throw new \LogicException('A class names a course that is not on record.'));
                }
                // A request of its instructor's waiting on it is moot once it is canceled (EVT-11).
                $this->changeRequests->withdrawOf($locked);
                if ($published) {
                    $this->hooks->announce(HookName::EventCanceled, ['eventId' => $locked->public_id]);
                }
                $this->unlocksChanged($this->accessOf([$locked])[$locked->id]);
            }
            $event->setRawAttributes($locked->getAttributes(), true);

            return $event;
        });
    }

    /**
     * Write an event whose facts, place and times were checked, in the open transaction: for a repeat and
     * for a new event. A published one is announced.
     *
     * @param  EventDetails  $facts  Its facts, settled.
     * @param  ?EventPlace  $place  Its place; null for none.
     * @param  list<PlannedMeeting>  $meetings  Its meetings, each with its areas.
     * @param  ?int  $firstOfRun  The row key of the first event of its run, for a repeat.
     * @param  bool  $published  Whether it is published as it is made.
     * @param  EventAccess  $access  What its registrations open, its places found.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function make(EventDetails $facts, ?EventPlace $place, array $meetings, ?int $firstOfRun, bool $published, EventAccess $access): Event
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('An event is made inside a transaction.');
        }
        $event = new Event(['first_of_run_event_id' => $firstOfRun, 'published_at' => $published ? CarbonImmutable::instance($this->days->now()) : null]);
        // A new event's pricing levels are its own, so a level given by another record's id is a copy of it.
        $facts = $facts->asCopy(true);
        $this->writeDetails($event, $facts);
        self::writePlace($event, $place);
        self::writeAccess($event, $access);
        $event->save();
        $this->writeTies($event, $facts);
        $this->writeAccessPlaces($event, $access);
        foreach ($meetings as $planned) {
            $meeting = new EventMeeting(['event_id' => $event->id, 'starts_at' => CarbonImmutable::instance($planned->span->start), 'ends_at' => CarbonImmutable::instance($planned->span->end)]);
            $meeting->save();
            self::writeAreas($meeting, $planned->areas);
        }
        if ($published) {
            $this->hooks->announce(HookName::EventPublished, ['eventId' => $event->public_id]);
            $this->unlocksChanged($access);
        }

        return $event;
    }

    /**
     * Whether some spans would clash in the areas they are wanted in with what the events held there hold,
     * checked under a lock on each area's row, taken in row-key order and held to the end of the
     * transaction, so the save that follows is seen by the next check. In each area a span held is a row of
     * a meeting naming that same area, for its part, else for the meeting: an area above or inside it is
     * another. The refusal names the other event to a person who may read it, and gives only its times and
     * the area to one who may not, as for a draft or a private use of the area (EVT-25): a published event
     * that is not private is read by anyone, and any other by a person who may read every event.
     *
     * @param  array<int, list<MeetingSpan>>  $wantedByArea  The spans wanted in each area, by the area's row key, each with its holder.
     * @param  list<int>  $except  The row keys of the events whose own meetings are not counted, which a change of several events moves together; empty for none.
     * @param  string  $field  The field the refusal names.
     * @param  ?\Closure(): bool  $readsEveryEvent  Whether the person who saves may read every event, asked only where the other event is a draft or private; null to name every event.
     * @return ?Refusal A refusal with code `areaClash` naming the area, the other event, where it may be read, and its time; null for none.
     *
     * @throws \LogicException When a key names no area, which a meeting area's foreign key rules out.
     */
    public function areaClashes(array $wantedByArea, array $except, string $field, ?\Closure $readsEveryEvent = null): ?Refusal
    {
        $wantedByArea = array_filter($wantedByArea, static fn (array $wanted): bool => $wanted !== []);
        ksort($wantedByArea);
        foreach (array_keys($wantedByArea) as $areaKey) {
            if (! $this->areas->lockForUpdate($areaKey)) {
                throw new \LogicException('A meeting names an area that is on record.');
            }
        }
        foreach ($wantedByArea as $areaKey => $wanted) {
            $from = min(array_map(static fn (MeetingSpan $span): \DateTimeImmutable => $span->start, $wanted));
            $until = max(array_map(static fn (MeetingSpan $span): \DateTimeImmutable => $span->end, $wanted));
            $query = $this->connections->connection()->table('event_meeting_areas')
                ->join('event_meetings', 'event_meetings.id', '=', 'event_meeting_areas.event_meeting_id')
                ->join('events', 'events.id', '=', 'event_meetings.event_id')
                ->where('event_meeting_areas.area_id', $areaKey)
                ->where('events.place_type', EventPlaceType::Area->value)
                ->whereNull('events.canceled_at')
                ->whereRaw('COALESCE(event_meeting_areas.starts_at, event_meetings.starts_at) < ?', [CarbonImmutable::instance($until)->format('Y-m-d H:i:s.uP')])
                ->whereRaw('COALESCE(event_meeting_areas.ends_at, event_meetings.ends_at) > ?', [CarbonImmutable::instance($from)->format('Y-m-d H:i:s.uP')])
                ->orderBy('event_meeting_areas.id')
                ->selectRaw('events.id AS event_key, COALESCE(event_meeting_areas.starts_at, event_meetings.starts_at) AS held_from, COALESCE(event_meeting_areas.ends_at, event_meetings.ends_at) AS held_until');
            if ($except !== []) {
                $query->whereNotIn('events.id', $except);
            }
            $held = [];
            foreach ($query->get() as $row) {
                $held[] = new MeetingSpan(CarbonImmutable::parse((string) $row->held_from)->toDateTimeImmutable(), CarbonImmutable::parse((string) $row->held_until)->toDateTimeImmutable(), (int) $row->event_key);
            }
            $clash = Spans::firstClash($wanted, $held);
            if ($clash !== null) {
                return $this->clashRefusal($areaKey, $clash[1], $field, $readsEveryEvent);
            }
        }

        return null;
    }

    /**
     * The refusal of a span wanted in an area at a time another holds it.
     *
     * @param  int  $areaKey  The area's row key.
     * @param  MeetingSpan  $other  The span it clashes with, held by an event's row key, or by another span of the same change.
     * @param  string  $field  The field the refusal names.
     * @param  ?\Closure(): bool  $readsEveryEvent  Whether the person who saves may read every event; null to name every event.
     */
    private function clashRefusal(int $areaKey, MeetingSpan $other, string $field, ?\Closure $readsEveryEvent): Refusal
    {
        $holders = $this->byKeys([$other->holder]);
        $titles = [];
        foreach ($this->rules->of($holders) as $key => $rules) {
            $titles[$key] = $rules->title;
        }
        $holder = $holders[0] ?? null;
        $hidden = $holder !== null && $readsEveryEvent !== null && ($holder->published_at === null || $holder->private) && ! $readsEveryEvent();
        $area = $this->areas->getByKeys([$areaKey])[$areaKey] ?? null;
        $what = match (true) {
            $hidden => 'another event',
            isset($titles[$other->holder]) => $titles[$other->holder],
            default => 'another of these meetings',
        };
        $words = ($area === null ? 'That area' : $area->name).' is held then by '.$what.', from '.$this->shown($other->start).' to '.$this->shown($other->end).'.';

        return new Refusal(RefusalCode::AreaClash, $words, 'A meeting overlaps a meeting the area is held for: '.$words, [$field => $words]);
    }

    /**
     * An event by its public id; null for none.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?Event
    {
        return Event::query()->where('public_id', $publicId)->first();
    }

    /**
     * Events by their row keys, in the order given.
     *
     * @param  list<int>  $keys  The row keys.
     * @return list<Event>
     */
    public function byKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $found = Event::query()->whereKey($keys)->get()->keyBy('id')->all();

        return array_values(array_filter(array_map(static fn (int $key): ?Event => $found[$key] ?? null, $keys)));
    }

    /**
     * The areas each meeting of some events is held in, in the order named, in one statement however many
     * events there are, kept for a request that only reads.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, list<MeetingArea>> By the meetings' row keys; a meeting that names none is left out.
     */
    public function meetingAreasOf(array $events): array
    {
        if ($events === []) {
            return [];
        }
        $keys = array_values(array_unique(array_map(static fn (Event $event): int => $event->id, $events)));
        $byEvent = $this->memo->many(self::class.'::meetingAreasOf', $keys, function (array $missing): array {
            $areas = [];
            $rows = $this->connections->connection()->table('event_meeting_areas')
                ->join('event_meetings', 'event_meetings.id', '=', 'event_meeting_areas.event_meeting_id')
                ->whereIn('event_meetings.event_id', $missing)
                ->orderBy('event_meeting_areas.event_meeting_id')
                ->orderBy('event_meeting_areas.position')
                ->get(['event_meetings.event_id', 'event_meeting_areas.event_meeting_id', 'event_meeting_areas.area_id', 'event_meeting_areas.starts_at', 'event_meeting_areas.ends_at']);
            foreach ($rows as $row) {
                $areas[(int) $row->event_id][(int) $row->event_meeting_id][] = new MeetingArea(
                    (int) $row->area_id,
                    $row->starts_at === null ? null : CarbonImmutable::parse((string) $row->starts_at)->toDateTimeImmutable(),
                    $row->ends_at === null ? null : CarbonImmutable::parse((string) $row->ends_at)->toDateTimeImmutable(),
                );
            }

            return $areas;
        });
        $areas = [];
        foreach ($byEvent as $meetings) {
            foreach ($meetings as $meetingKey => $named) {
                $areas[$meetingKey] = $named;
            }
        }

        return $areas;
    }

    /**
     * The calendar place's area of some events (EVT-25): the first area named on each one's first meeting.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, int> The area's row key by the event's row key; an event in no area, or with no meeting or none named, is left out.
     */
    public function firstAreasOf(array $events): array
    {
        $events = array_values(array_filter($events, static fn (Event $event): bool => $event->place_type === EventPlaceType::Area));
        $meetings = $this->meetingsOf($events);
        $areas = $this->meetingAreasOf($events);
        $first = [];
        foreach ($meetings as $eventKey => $own) {
            $named = $areas[$own[0]->id] ?? [];
            if ($named !== []) {
                $first[$eventKey] = $named[0]->areaKey;
            }
        }

        return $first;
    }

    /**
     * The meetings of some events, each event's first first.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, list<EventMeeting>> By the events' row keys; an event with none is left out.
     */
    public function meetingsOf(array $events): array
    {
        if ($events === []) {
            return [];
        }
        $keys = array_values(array_unique(array_map(static fn (Event $event): int => $event->id, $events)));
        $meetings = $this->memo->many(self::class.'::meetingsOf', $keys, static function (array $missing): array {
            $meetings = [];
            foreach (EventMeeting::query()->whereIn('event_id', $missing)->orderBy('starts_at')->orderBy('id')->get() as $meeting) {
                $meetings[$meeting->event_id][] = $meeting;
            }

            return $meetings;
        });
        // In the order one statement would give them: by each event's first meeting.
        uasort($meetings, static fn (array $one, array $other): int => [$one[0]->starts_at, $one[0]->id] <=> [$other[0]->starts_at, $other[0]->id]);

        return $meetings;
    }

    /**
     * An event's own facts as they stand: a general event's title, text, categories, who can come,
     * whether agreements are asked, pricing levels offered, each by its id, length and seats among them, and none of those for a class, whose
     * record of what it ran at is not its own to change.
     *
     * @param  Event  $event  The event.
     */
    public function getDetails(Event $event): EventDetails
    {
        $general = $event->course_id === null;
        $rules = $general ? $this->rules->one($event) : null;

        return new EventDetails(
            $general ? $event->title : null,
            $general ? $event->description : null,
            $rules->categoryKeys ?? [],
            $event->course_id,
            $rules?->whoCanCome,
            $general ? $event->agreements_asked : null,
            $event->private,
            $event->note,
            $event->registration,
            $general ? $event->seat_limit : null,
            $general ? array_map(static fn (PricingLevelDetails $level): PricingLevelInput => $level->asInput(true, true), array_values(array_filter($this->levels->ofEvents([$event->id])[$event->id], static fn (PricingLevelDetails $level): bool => ! $level->retired))) : [],
            $general ? $event->length_seconds : null,
            $event->cancel_hours_before,
            $event->cancellation_fee_percent,
            $event->registration_closes_hours_before,
            $event->guest_limit,
            $event->waitlist_mode,
            $general ? $event->pricing_level_change_hours_before : null,
            $general && $event->keeps_materials_fee,
            ! $general || $event->pricing_level_change_allowed,
        );
    }

    /**
     * What an event is and who can come, as it is read now: a class's from its course ({@see EventRules}).
     *
     * @param  Event  $event  The event.
     */
    public function rulesOf(Event $event): EventRuleSet
    {
        return $this->rules->one($event);
    }

    /**
     * What each of some events is and who can come, as {@see rulesOf()} reads one, read for them all at once,
     * in a number of statements that does not grow with them.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, EventRuleSet> By the events' row keys.
     */
    public function rulesOfEach(array $events): array
    {
        return $this->rules->of($events);
    }

    /**
     * Who an event is for: a general event's own, a class's course's.
     *
     * @param  Event  $event  The event.
     */
    public function audienceOf(Event $event): EventAudience
    {
        return $this->rules->one($event)->whoCanCome->audience;
    }

    /**
     * Whether a meeting among these has started: its start is now or past.
     *
     * @param  list<EventMeeting>  $meetings  An event's meetings.
     */
    public function hasStarted(array $meetings): bool
    {
        $now = $this->days->now();
        foreach ($meetings as $meeting) {
            if ($meeting->starts_at <= $now) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an event with these meetings is over: it has one, and the last has ended.
     *
     * @param  list<EventMeeting>  $meetings  Its meetings.
     */
    public function isOver(array $meetings): bool
    {
        if ($meetings === []) {
            return false;
        }
        $now = $this->days->now();
        foreach ($meetings as $meeting) {
            if ($meeting->ends_at > $now) {
                return false;
            }
        }

        return true;
    }

    /**
     * An event's place as it is stored; null for none.
     *
     * @param  Event  $event  The event.
     */
    public static function storedPlace(Event $event): ?EventPlace
    {
        return $event->place_type === null ? null : new EventPlace($event->place_type, $event->online_link, $event->place_words);
    }

    /**
     * The refusal of a reference that names nothing on record, or something retired.
     *
     * @param  string  $field  The field.
     * @param  string  $why  What is wrong with it.
     */
    public static function unknown(string $field, string $why): Refusal
    {
        return new Refusal(RefusalCode::UnknownReference, 'That names nothing on record that is in use.', "{$field} names nothing on record that is in use.", [$field => $why]);
    }

    /**
     * The refusal of a change to a canceled event.
     */
    public static function canceled(): Refusal
    {
        return new Refusal(RefusalCode::EventCanceled, 'This event was canceled, and changes no more.', 'The event was canceled.');
    }

    /**
     * The refusal of a change to an event that is over.
     */
    public static function ended(): Refusal
    {
        return new Refusal(RefusalCode::EventEnded, 'This event is over.', 'The last meeting of the event has ended.');
    }

    /**
     * A meeting's moment as an admin reads it: the day and time where the organization is.
     *
     * @param  \DateTimeImmutable  $moment  The moment.
     */
    private function shown(\DateTimeImmutable $moment): string
    {
        return $this->days->local($moment)->format('Y-m-d H:i');
    }

    /**
     * The facts a new event starts from with nothing to fill it: a general event with no title yet, for
     * everyone with every band alone, registered for here, asking the agreements of its place, not private, on the settings'
     * terms, its close of registration among them, with one pricing level stating nothing.
     */
    private function blank(): EventDetails
    {
        return new EventDetails(null, '', [], null, new WhoCanCome(EventAudience::Everyone, new AgeLines([])), true, false, null, EventRegistration::Here, null, [PricingLevelInput::blank()], null,
            $this->settings->integer(EventTermsSettings::CANCEL_HOURS_BEFORE), $this->settings->integer(EventTermsSettings::CANCELLATION_FEE_PERCENT), $this->settings->integer(EventTermsSettings::REGISTRATION_CLOSES_HOURS_BEFORE));
    }

    /**
     * The facts a new event started from a previous one takes (R412): everything of the previous event's
     * own but its note, which is for that one event, and how its waiting list works, which a new event takes
     * from the organization's default unless it is sent (EVT-31). Its pricing levels are copies of the
     * previous event's, each a level of its own, in the class of its type. A class's rules, pricing levels,
     * length and seats are its course's, so they are not among them.
     *
     * @param  Event  $from  The previous event.
     */
    private function startedFrom(Event $from): EventDetails
    {
        $facts = $this->getDetails($from)->asCopy(false);

        return new EventDetails($facts->title, $facts->description, $facts->categoryKeys, $facts->courseKey, $facts->whoCanCome, $facts->agreementsAsked, $facts->private, null, $facts->registration, $facts->seats, $facts->pricingLevels, $facts->lengthSeconds, $facts->cancelHoursBefore, $facts->cancellationFeePercent, $facts->registrationClosesHoursBefore, $facts->guestLimit,
            pricingLevelChangeHoursBefore: $facts->pricingLevelChangeHoursBefore, pricingLevelChangeAllowed: $facts->pricingLevelChangeAllowed);
    }

    /**
     * The facts of a class of a course: the course named, and what is the class's own kept. Of the course,
     * only the terms its classes start with are copied, each one it states, as the class's own (EVT-1, EVT-7),
     * which a later change of the course's changes nothing of; its rules, pricing levels, length and seats are
     * read from it.
     *
     * @param  EventDetails  $base  The facts so far.
     * @param  CourseDetails  $course  The course.
     * @param  bool  $takesTerms  Whether the course's terms are copied: for a new class, and not for one started from another, which keeps the terms it copies.
     */
    private static function fromCourse(EventDetails $base, CourseDetails $course, bool $takesTerms = true): EventDetails
    {
        $terms = $takesTerms ? $course->terms : null;

        return new EventDetails(null, null, [], $course->key, null, null, $base->private, $base->note, $base->registration, null, [], null, $terms->cancelHoursBefore ?? $base->cancelHoursBefore,
            $terms->cancellationFeePercent ?? $base->cancellationFeePercent, $terms->registrationClosesHoursBefore ?? $base->registrationClosesHoursBefore, $base->guestLimit, $base->waitlistMode);
    }

    /**
     * Whether a general event allows a person to change their pricing level after what was sent (EVT-44):
     * as sent, else allowed where hours were sent, else as before.
     *
     * @param  EventInput  $input  What was sent.
     * @param  bool  $before  Whether it allowed a change before: its own, its course's, or a previous event's.
     */
    private static function changeAllowed(EventInput $input, bool $before): bool
    {
        if ($input->has(PricingLevelChangeFields::ALLOWED) && $input->pricingLevelChangeAllowed !== null) {
            return $input->pricingLevelChangeAllowed;
        }

        return ($input->has(PricingLevelChangeFields::FIELD) && $input->pricingLevelChangeHoursBefore !== null) || $before;
    }

    /**
     * The facts after what was sent, checked and settled.
     *
     * @param  EventDetails  $base  The facts before.
     * @param  EventInput  $input  What was sent.
     * @param  ?EventDetails  $current  The event's facts as they stand, for a change: a retired category or
     *                                  course it names already is kept; null for a new event.
     * @param  ?Event  $event  The event changed, for whether its course may change; null for a new event.
     * @return EventDetails|Refusal The refusals of {@see create()} and {@see change()} for its facts.
     */
    private function applied(EventDetails $base, EventInput $input, ?EventDetails $current, ?Event $event = null): EventDetails|Refusal
    {
        $courseKey = $base->courseKey;
        $course = null;
        if ($input->has('courseId')) {
            $courseKey = null;
            if ($input->courseId !== null) {
                $course = $this->courses->find($input->courseId);
                if ($course === null || ($course->retired && $course->key !== $current?->courseKey)) {
                    return self::unknown('courseId', 'No course in use has that id.');
                }
                $courseKey = $course->key;
            }
        }
        if ($event !== null && $courseKey !== $current?->courseKey && $event->published_at !== null) {
            return new Refusal(RefusalCode::CourseFixed, 'An event\'s course changes only before it is published.', 'The event is published, so its course is fixed.', ['courseId' => 'It is published, so its course stays as it is.']);
        }
        if ($event !== null && $courseKey !== $current?->courseKey && $event->recorded_at !== null) {
            return new Refusal(RefusalCode::CourseFixed, 'A class that is over keeps its course.', 'The class is over and keeps what it ran at, so its course is fixed.', ['courseId' => 'It is over, so its course stays as it is.']);
        }
        if ($courseKey !== null) {
            $course ??= $this->courses->getByKeys([$courseKey])[$courseKey] ?? null;
            if ($course === null) {
                return self::unknown('courseId', 'No course in use has that id.');
            }
            $sent = $input->getCourseDetailsSent();
            if ($sent !== []) {
                $words = 'This is set on the course, and every class of it follows it. Change it on the course.';
                $fields = array_fill_keys($sent, $words);
                if (isset($fields[AgreementsAskedFields::FIELD])) {
                    $fields[AgreementsAskedFields::FIELD] = AgreementsAskedFields::CLASS_WORDS;
                }

                return new Refusal(RefusalCode::SetOnTheCourse, 'What a class is and who can attend are set on its course. Change them on the course.', 'A class is sent none of its course\'s details: '.implode(', ', $sent).'.', $fields);
            }
        }
        $general = $courseKey === null;
        $wasClass = $base->courseKey !== null;
        $from = $general && $wasClass ? ($this->courses->getByKeys([$base->courseKey])[$base->courseKey] ?? null) : null;
        $title = $input->has('title') ? $input->title : ($from === null ? $base->title : $from->name);
        $description = $input->has('description') ? $input->description : ($from === null ? $base->description : $from->description);
        $whoCanCome = $input->has('whoCanCome') ? null : ($from === null ? $base->whoCanCome : $from->whoCanCome);
        if ($general && $input->has('whoCanCome')) {
            $checked = $this->ageLines->check($input->ageLines ?? []);
            if ($checked instanceof Refusal) {
                return $checked;
            }
            $whoCanCome = new WhoCanCome($input->audience ?? EventAudience::Everyone, $checked);
        }
        $categoryKeys = $from === null ? $base->categoryKeys : $from->categoryKeys;
        if ($input->has('categoryIds')) {
            $categoryKeys = [];
            foreach ($input->categoryIds ?? [] as $index => $id) {
                $category = $this->categories->find($id);
                if ($category === null || ($category->retired && ! in_array($category->key, $current->categoryKeys ?? [], true))) {
                    return self::unknown("categoryIds.{$index}", 'No category in use has this id.');
                }
                $categoryKeys[] = $category->key;
            }
        }
        $categoryKeys = array_values(array_unique($categoryKeys));
        if ($general) {
            if ($title === null || trim($title) === '') {
                return StandardRefusals::invalidArgument(['title' => 'A general event has a title.']);
            }
            if ($categoryKeys === [] || count($categoryKeys) > self::MOST_CATEGORIES) {
                return StandardRefusals::invalidArgument(['categoryIds' => 'A general event names one to '.self::MOST_CATEGORIES.' categories.']);
            }
        }
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        // A draft made general takes copies of its course's pricing levels, length and seats as its own.
        $levels = $from === null ? $base->pricingLevels : array_map(static fn (PricingLevelDetails $level): PricingLevelInput => $level->asInput(false, false), array_values(array_filter($from->pricingLevels, static fn (PricingLevelDetails $level): bool => ! $level->retired)));
        if ($input->has('pricingLevels') && $input->pricingLevels !== null) {
            $refusal = PricingLevels::refusal($input->pricingLevels, $currency) ?? $this->levels->unknownRefusal(null, $event?->id, $input->pricingLevels);
            if ($refusal !== null) {
                return $refusal;
            }
            $levels = $input->pricingLevels;
        }
        if ($levels === []) {
            $levels = [PricingLevelInput::blank()];
        }
        $whoCanCome ??= new WhoCanCome(EventAudience::Everyone, new AgeLines([]));
        $audience = $course === null ? $whoCanCome->audience : $course->whoCanCome->audience;

        $settled = (new EventDetails(
            $title,
            $description ?? '',
            $categoryKeys,
            $courseKey,
            $whoCanCome,
            $input->has('agreementsAsked') && $input->agreementsAsked !== null ? $input->agreementsAsked : ($from === null ? ($base->agreementsAsked ?? true) : true),
            $input->has('private') && $input->private !== null ? $input->private : $base->private,
            $input->has('note') ? ($input->note === null || trim($input->note) === '' ? null : $input->note) : $base->note,
            $input->has('registration') && $input->registration !== null ? $input->registration : $base->registration,
            $input->has('seats') ? $input->seats : ($from === null ? $base->seats : $from->seats),
            $levels,
            $from === null ? $base->lengthSeconds : $from->lengthSeconds,
            $input->has('cancelHoursBefore') ? $input->cancelHoursBefore : $base->cancelHoursBefore,
            $input->has('cancellationFeePercent') ? $input->cancellationFeePercent : $base->cancellationFeePercent,
            $input->has('registrationClosesHoursBefore') ? $input->registrationClosesHoursBefore : $base->registrationClosesHoursBefore,
            $input->has('guestLimit') && $input->guestLimit !== null ? $input->guestLimit : $base->guestLimit,
            $input->has('waitlistMode') ? $input->waitlistMode : $base->waitlistMode,
            $input->has('pricingLevelChangeHoursBefore') ? $input->pricingLevelChangeHoursBefore : ($from === null ? $base->pricingLevelChangeHoursBefore : $from->pricingLevelChangeHoursBefore),
            $input->has(KeepsMaterialsFeeFields::FIELD) && $input->keepsMaterialsFee !== null ? $input->keepsMaterialsFee : ($from === null ? $base->keepsMaterialsFee : $from->keepsMaterialsFee),
            self::changeAllowed($input, $from === null ? $base->pricingLevelChangeAllowed : $from->pricingLevelChangeAllowed),
        ))->settled($currency, $audience);
        $both = $settled->courseKey === null ? PricingLevels::bothLimitsRefusal($settled->seats, $settled->pricingLevels) : null;
        if ($both !== null) {
            return $both;
        }
        // Guests are judged only where the change itself asks for some (R569): the stored number is what the
        // admin asked, and the limit in force is derived ({@see GuestRule::limitOf()}), so a change that does
        // not send it is never refused for what stands in the way of guests.
        if ($input->has('guestLimit') && ($input->guestLimit ?? 0) > 0 && $settled->guestLimit > 0) {
            $prices = [];
            $stated = $course === null ? $settled->pricingLevels : array_values(array_filter($course->pricingLevels, static fn (PricingLevelDetails $level): bool => ! $level->retired));
            foreach ($stated as $place => $level) {
                [$member, $nonmember, $materials] = EventDetails::pricesOf($settled->registration, $settled->private, $audience, $currency, $level->memberPrice, $level->nonmemberPrice, $level->materialsFee);
                $field = PricingLevels::FIELD.'.'.$place;
                $prices = [...$prices, $field.'.memberPrice' => $member, $field.'.nonmemberPrice' => $nonmember, $field.'.materialsFee' => $materials];
            }
            $inTheWay = GuestRule::inTheWay(
                $settled->registration,
                $prices,
                $course === null ? ($settled->agreementsAsked ?? true) : true,
                ($course === null ? $whoCanCome : $course->whoCanCome)->ageLines,
                $course !== null && $this->certifications->requiredOf([$course->key]) !== [],
            );
            if ($inTheWay !== []) {
                return new Refusal(RefusalCode::GuestsNotAllowed, 'Guests come only to an event registered for here, with nothing to pay, no agreements asked, no certification required, and open to every age alone.', 'The event as it would stand takes no guests: '.implode(', ', array_keys($inTheWay)).'.', ['guestLimit' => 'Set it to 0, or change what stands in the way.', ...$inTheWay]);
            }
        }

        return $settled;
    }

    /**
     * Why facts copied from a previous event cannot be a new event's: a category or a course retired since.
     *
     * @param  EventDetails  $facts  The facts.
     */
    private function refusalOfRetired(EventDetails $facts): ?Refusal
    {
        foreach ($this->categories->getByKeys($facts->categoryKeys) as $category) {
            if ($category->retired) {
                return self::unknown('categoryIds', 'The previous event names a deleted category: send categoryIds.');
            }
        }
        if ($facts->courseKey !== null && ($this->courses->getByKeys([$facts->courseKey])[$facts->courseKey] ?? null)?->retired !== false) {
            return self::unknown('courseId', 'The previous event\'s course is deleted: send courseId.');
        }

        return null;
    }

    /**
     * Take the areas some meetings name for update before they are read, after the event's own row, in
     * row-key order, so a save that puts a meeting in an area being retired waits for the retiring and then
     * reads the area retired (ACC-29). An area not on record takes no lock.
     *
     * @param  list<MeetingInput>  $meetings  The meetings as sent.
     */
    private function holdNamedAreas(array $meetings): void
    {
        $keys = [];
        foreach ($meetings as $meeting) {
            foreach ($meeting->areas as $area) {
                $found = $this->areas->find($area->areaId);
                if ($found !== null) {
                    $keys[$found->key] = $found->key;
                }
            }
        }
        ksort($keys);
        foreach ($keys as $key) {
            $this->areas->lockForUpdate($key);
        }
    }

    /**
     * A place as sent, resolved.
     *
     * @param  EventPlaceInput  $place  The place.
     */
    private static function placeOf(EventPlaceInput $place): EventPlace
    {
        return new EventPlace($place->type, $place->type === EventPlaceType::Online ? $place->onlineLink : null, $place->type === EventPlaceType::Elsewhere ? $place->words : null);
    }

    /**
     * Meetings with their areas resolved (EVT-25): a meeting of an event in areas names one or more, a meeting
     * of another place, or of none, names none; a part is given whole or not at all, and lies inside its
     * meeting; parts may overlap, need not fill the meeting, and an area may be named twice. An area not on
     * record, or retired, is refused, unless the meeting it is named on holds it already.
     *
     * @param  list<array{0: MeetingInput, 1: MeetingSpan}>  $spans  The meetings with their ends, in order of their starts.
     * @param  list<MeetingInput>  $sent  The meetings as sent, whose order names the field at fault.
     * @param  ?EventPlaceType  $type  The type of the event's place; null for none yet.
     * @param  array<string, list<int>>  $held  The row keys of the areas each meeting the event has holds already, by the meeting's public id.
     * @return list<PlannedMeeting>|Refusal In the order of `$spans`; a refusal: `invalidArgument` naming the
     *                                      meeting's `areas`, or a part's `startsAt` or `endsAt`;
     *                                      `unknownReference` naming an area's `areaId`.
     */
    private function plannedOf(array $spans, array $sent, ?EventPlaceType $type, array $held): array|Refusal
    {
        $found = [];
        $planned = [];
        foreach ($spans as [$input, $span]) {
            $index = (int) array_search($input, $sent, true);
            if ($type === EventPlaceType::Area && $input->areas === []) {
                return StandardRefusals::invalidArgument(["meetings.{$index}.areas" => 'Name the area it is held in.']);
            }
            if ($type !== EventPlaceType::Area && $input->areas !== []) {
                return StandardRefusals::invalidArgument(["meetings.{$index}.areas" => 'Only an event held in an area names areas.']);
            }
            $areas = [];
            foreach ($input->areas as $position => $area) {
                $field = "meetings.{$index}.areas.{$position}";
                if (($area->startsAt === null) !== ($area->endsAt === null)) {
                    return StandardRefusals::invalidArgument([$field.($area->startsAt === null ? '.startsAt' : '.endsAt') => 'Give both the start and the end of the part, or neither for the whole meeting.']);
                }
                if ($area->startsAt !== null && $area->endsAt !== null) {
                    if ($area->endsAt <= $area->startsAt) {
                        return StandardRefusals::invalidArgument([$field.'.endsAt' => 'A part ends after it starts.']);
                    }
                    if ($area->startsAt < $span->start) {
                        return StandardRefusals::invalidArgument([$field.'.startsAt' => 'A part starts inside its meeting.']);
                    }
                    if ($area->endsAt > $span->end) {
                        return StandardRefusals::invalidArgument([$field.'.endsAt' => 'A part ends inside its meeting.']);
                    }
                }
                $facts = $found[$area->areaId] ??= $this->areas->find($area->areaId) ?? false;
                if ($facts === false || ($facts->retired && ! in_array($facts->key, $held[$input->id ?? ''] ?? [], true))) {
                    return self::unknown("{$field}.areaId", 'No area that is not retired has that id.');
                }
                $areas[] = new MeetingArea($facts->key, $area->startsAt, $area->endsAt);
            }
            $planned[] = new PlannedMeeting($span, $areas);
        }

        return $planned;
    }

    /**
     * Whether two lists of a meeting's areas name the same areas for the same parts, in the same order.
     *
     * @param  list<MeetingArea>  $one  The one.
     * @param  list<MeetingArea>  $other  The other.
     */
    private static function sameAreas(array $one, array $other): bool
    {
        if (count($one) !== count($other)) {
            return false;
        }
        foreach ($one as $index => $area) {
            if (! $area->sameAs($other[$index])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Write a meeting's areas whole, in the order named: its rows are removed and written again, so their
     * order never trips the unique position.
     *
     * @param  EventMeeting  $meeting  The meeting, saved.
     * @param  list<MeetingArea>  $areas  Its areas.
     */
    private static function writeAreas(EventMeeting $meeting, array $areas): void
    {
        foreach (EventMeetingArea::query()->where('event_meeting_id', $meeting->id)->orderBy('position')->get()->all() as $row) {
            $row->delete();
        }
        foreach ($areas as $index => $area) {
            (new EventMeetingArea([
                'event_meeting_id' => $meeting->id,
                'area_id' => $area->areaKey,
                'position' => $index + 1,
                'starts_at' => $area->startsAt === null ? null : CarbonImmutable::instance($area->startsAt),
                'ends_at' => $area->endsAt === null ? null : CarbonImmutable::instance($area->endsAt),
            ]))->save();
        }
    }

    /**
     * Meetings as sent, each with its end, in order of their starts, with the index each was sent at.
     *
     * @param  list<MeetingInput>  $meetings  The meetings.
     * @param  ?int  $lengthSeconds  The event's length, for a meeting sent with no end: a class's course's.
     * @param  bool  $class  Whether the event is a class, whose length is its course's.
     * @return list<array{0: MeetingInput, 1: MeetingSpan}>|Refusal A refusal with code `invalidArgument` naming
     *                                                              a meeting with no end and no length to
     *                                                              take it from, or `meetings` for two that
     *                                                              overlap.
     */
    private function spansOf(array $meetings, ?int $lengthSeconds, bool $class): array|Refusal
    {
        $spans = [];
        foreach ($meetings as $index => $meeting) {
            $end = $meeting->endsAt;
            if ($end === null) {
                if ($lengthSeconds === null) {
                    return StandardRefusals::invalidArgument(["meetings.{$index}.endsAt" => $class ? 'Give its end: its course has no duration to take it from.' : 'Give its end: the event has no length to take it from.']);
                }
                $end = $meeting->startsAt->modify("+{$lengthSeconds} seconds");
            }
            if ($end <= $meeting->startsAt) {
                return StandardRefusals::invalidArgument(["meetings.{$index}.endsAt" => 'A meeting ends after it starts.']);
            }
            $spans[] = [$meeting, new MeetingSpan($meeting->startsAt, $end)];
        }
        usort($spans, static fn (array $a, array $b): int => $a[1]->start <=> $b[1]->start);
        for ($index = 1; $index < count($spans); $index++) {
            if ($spans[$index - 1][1]->overlaps($spans[$index][1])) {
                return StandardRefusals::invalidArgument(['meetings' => 'Two meetings of one event overlap.']);
            }
        }

        return $spans;
    }

    /**
     * Write an event's meetings: one sent with an id moves that one, one with none is new, one not sent is
     * removed with its areas. A meeting removed, or moved to another start, loses what is recorded of it
     * first (INS-2): a start pressed for the old time is no start of the new one. One whose start stays keeps
     * it. A meeting's areas are written again whole where they change.
     *
     * @param  Event  $event  The event, locked.
     * @param  list<array{0: MeetingInput, 1: MeetingSpan}>  $spans  The meetings sent, with their ends.
     * @param  list<PlannedMeeting>  $planned  The same meetings with their areas, in the same order.
     * @param  array<string, EventMeeting>  $existing  The meetings it has, by public id.
     * @return bool Whether any meeting, or any meeting's areas, changed.
     */
    private function writeMeetings(Event $event, array $spans, array $planned, array $existing): bool
    {
        $changed = false;
        $kept = [];
        $areas = $this->meetingAreasOf([$event]);
        foreach ($spans as $position => [$input, $span]) {
            $meeting = $input->id === null ? new EventMeeting(['event_id' => $event->id]) : $existing[$input->id];
            $kept[] = $input->id;
            $start = CarbonImmutable::instance($span->start);
            $end = CarbonImmutable::instance($span->end);
            $wanted = $planned[$position]->areas;
            if ($meeting->exists && ! self::sameAreas($areas[$meeting->id] ?? [], $wanted)) {
                self::writeAreas($meeting, $wanted);
                $changed = true;
            }
            if ($meeting->exists && $meeting->starts_at->equalTo($start) && $meeting->ends_at->equalTo($end)) {
                continue;
            }
            if ($meeting->exists && ! $meeting->starts_at->equalTo($start)) {
                $this->removal->deleteForMeeting($meeting->id);
            }
            $new = ! $meeting->exists;
            $meeting->starts_at = $start;
            $meeting->ends_at = $end;
            $meeting->save();
            if ($new) {
                self::writeAreas($meeting, $wanted);
            }
            $changed = true;
        }
        foreach ($existing as $id => $meeting) {
            if (! in_array($id, $kept, true)) {
                $this->removal->deleteForMeeting($meeting->id);
                self::writeAreas($meeting, []);
                $meeting->delete();
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * Put an event's facts on its record, unsaved. A class's record of what it ran at is left as it is.
     *
     * @param  Event  $event  The event.
     * @param  EventDetails  $facts  Its facts, settled.
     */
    private function writeDetails(Event $event, EventDetails $facts): void
    {
        $event->fill($event->recorded_at !== null ? [
            'private' => $facts->private,
            'note' => $facts->note,
            'registration' => $facts->registration,
            'cancel_hours_before' => $facts->cancelHoursBefore,
            'cancellation_fee_percent' => $facts->cancellationFeePercent,
            'registration_closes_hours_before' => $facts->registrationClosesHoursBefore,
            'guest_limit' => $facts->guestLimit,
            'waitlist_mode' => $facts->waitlistMode,
            'keeps_materials_fee' => false,
        ] : [
            'title' => $facts->title,
            'description' => $facts->description,
            'course_id' => $facts->courseKey,
            'audience' => $facts->whoCanCome?->audience,
            'private' => $facts->private,
            'note' => $facts->note,
            'registration' => $facts->registration,
            'seat_limit' => $facts->seats,
            'length_seconds' => $facts->lengthSeconds,
            'agreements_asked' => $facts->agreementsAsked,
            'pricing_level_change_hours_before' => $facts->pricingLevelChangeHoursBefore,
            'pricing_level_change_allowed' => $facts->pricingLevelChangeAllowed,
            'keeps_materials_fee' => $facts->keepsMaterialsFee,
            'cancel_hours_before' => $facts->cancelHoursBefore,
            'cancellation_fee_percent' => $facts->cancellationFeePercent,
            'registration_closes_hours_before' => $facts->registrationClosesHoursBefore,
            'guest_limit' => $facts->guestLimit,
            'waitlist_mode' => $facts->waitlistMode,
        ]);
    }

    /**
     * Put an event's place on its record, unsaved.
     *
     * @param  Event  $event  The event.
     * @param  ?EventPlace  $place  Its place; null for none.
     */
    private static function writePlace(Event $event, ?EventPlace $place): void
    {
        $event->fill(['place_type' => $place?->type, 'online_link' => $place?->onlineLink, 'place_words' => $place?->words]);
    }

    /**
     * Put the three columns of what an event's registrations open on its record, unsaved.
     *
     * @param  Event  $event  The event.
     * @param  EventAccess  $access  What they open.
     */
    private static function writeAccess(Event $event, EventAccess $access): void
    {
        $event->fill([
            'access_starts_before_seconds' => $access->startsBeforeSeconds,
            'access_ends_after_seconds' => $access->endsAfterSeconds,
            'instructor_first_at_outside_doors' => $access->instructorFirstAtOutsideDoors,
        ]);
    }

    /**
     * Tell the access part of the places an event keeps unlocked, as its arrangements stood before and after
     * a change, once for the save (HW-7, EVT-39): its hardware is told at once, and the moments up to the
     * clock's next look are queued.
     *
     * @param  EventAccess  ...$arrangements  The arrangements, before and after.
     */
    private function unlocksChanged(EventAccess ...$arrangements): void
    {
        $areaKeys = [];
        $toolKeys = [];
        foreach ($arrangements as $access) {
            foreach (array_keys($access->unlockSeconds) as $key) {
                $areaKeys[$key] = $key;
            }
            foreach (array_keys($access->toolUnlockSeconds) as $key) {
                $toolKeys[$key] = $key;
            }
        }
        $this->unlockChanges->handleChange(array_values($areaKeys), array_values($toolKeys));
    }

    /**
     * Write the places an event's registrations open, whole: each named given a row, an area's row given
     * how long its door is kept unlocked, a tool's row given whether it waits, and each other's row
     * removed. A row that does not change is not written.
     *
     * @param  Event  $event  The event, saved.
     * @param  EventAccess  $access  What they open from now.
     */
    private function writeAccessPlaces(Event $event, EventAccess $access): void
    {
        $hadAreas = [];
        foreach (EventAccessArea::query()->where('event_id', $event->id)->get()->all() as $row) {
            if (! in_array($row->area_id, $access->areaKeys, true)) {
                $row->delete();

                continue;
            }
            $hadAreas[] = $row->area_id;
            $row->unlock_seconds = $access->unlockSeconds[$row->area_id] ?? null;
            if ($row->isDirty()) {
                $row->save();
            }
        }
        foreach ($access->areaKeys as $key) {
            if (! in_array($key, $hadAreas, true)) {
                (new EventAccessArea(['event_id' => $event->id, 'area_id' => $key, 'unlock_seconds' => $access->unlockSeconds[$key] ?? null]))->save();
            }
        }
        $tools = $access->tools;
        foreach (EventAccessTool::query()->where('event_id', $event->id)->get()->all() as $row) {
            if (! array_key_exists($row->tool_id, $tools)) {
                $row->delete();

                continue;
            }
            $row->instructor_first = $tools[$row->tool_id];
            $row->unlock_seconds = $access->toolUnlockSeconds[$row->tool_id] ?? null;
            if ($row->isDirty()) {
                $row->save();
            }
            unset($tools[$row->tool_id]);
        }
        foreach ($tools as $key => $instructorFirst) {
            (new EventAccessTool(['event_id' => $event->id, 'tool_id' => $key, 'instructor_first' => $instructorFirst, 'unlock_seconds' => $access->toolUnlockSeconds[$key] ?? null]))->save();
        }
    }

    /**
     * Write a general event's categories and age lines as its facts name them, adding and removing rows: a
     * class has none of its own, so every row it had is removed, but for those of its record of what it ran
     * at, which are left as they are.
     *
     * @param  Event  $event  The event, saved.
     * @param  EventDetails  $facts  Its facts.
     */
    private function writeTies(Event $event, EventDetails $facts): void
    {
        if ($event->recorded_at !== null) {
            return;
        }
        // A general event's levels are given whole; a class's are its course's, so any of its own is retired.
        if ($facts->courseKey === null) {
            $this->levels->write(null, $event->id, $facts->pricingLevels);
        } else {
            $this->levels->retireOwnOf($event->id);
        }
        $links = EventCategoryLink::query()->where('event_id', $event->id)->get();
        foreach ($links as $link) {
            if (! in_array($link->event_category_id, $facts->categoryKeys, true)) {
                $link->delete();
            }
        }
        $had = $links->pluck('event_category_id')->all();
        foreach ($facts->categoryKeys as $key) {
            if (! in_array($key, $had, true)) {
                (new EventCategoryLink(['event_id' => $event->id, 'event_category_id' => $key]))->save();
            }
        }
        $lines = $facts->whoCanCome === null ? [] : $facts->whoCanCome->ageLines->all();
        foreach (EventAgeLine::query()->where('event_id', $event->id)->get() as $row) {
            $line = $lines[$row->from_age] ?? null;
            if ($line === null) {
                $row->delete();
            } elseif ($line !== $row->line) {
                $row->line = $line;
                $row->save();
            }
            unset($lines[$row->from_age]);
        }
        foreach ($lines as $fromAge => $line) {
            (new EventAgeLine(['event_id' => $event->id, 'from_age' => $fromAge, 'line' => $line]))->save();
        }
    }

    /**
     * The API's names of the facts that differ between two.
     *
     * @param  EventDetails  $before  The facts before.
     * @param  EventDetails  $after  The facts after.
     * @return list<string>
     */
    private static function changedFields(EventDetails $before, EventDetails $after): array
    {
        $sameGroup = static fn (?WhoCanCome $a, ?WhoCanCome $b): bool => $a === null || $b === null ? $a === $b : $a->sameAs($b);
        $sortedKeys = static function (array $keys): array {
            sort($keys);

            return $keys;
        };
        $changed = [
            'title' => $before->title !== $after->title,
            'description' => $before->description !== $after->description,
            'categoryIds' => $sortedKeys($before->categoryKeys) !== $sortedKeys($after->categoryKeys),
            'courseId' => $before->courseKey !== $after->courseKey,
            'whoCanCome' => ! $sameGroup($before->whoCanCome, $after->whoCanCome),
            'private' => $before->private !== $after->private,
            'note' => $before->note !== $after->note,
            'registration' => $before->registration !== $after->registration,
            'seats' => $before->seats !== $after->seats,
            'pricingLevels' => ! PricingLevelInput::sameLists($before->pricingLevels, $after->pricingLevels),
            'agreementsAsked' => $before->agreementsAsked !== $after->agreementsAsked,
            'terms' => $before->cancelHoursBefore !== $after->cancelHoursBefore || $before->cancellationFeePercent !== $after->cancellationFeePercent,
            'registrationClosesHoursBefore' => $before->registrationClosesHoursBefore !== $after->registrationClosesHoursBefore,
            'guestLimit' => $before->guestLimit !== $after->guestLimit,
            'waitlistMode' => $before->waitlistMode !== $after->waitlistMode,
            'pricingLevelChangeHoursBefore' => $before->pricingLevelChangeHoursBefore !== $after->pricingLevelChangeHoursBefore || $before->pricingLevelChangeAllowed !== $after->pricingLevelChangeAllowed,
            'keepsMaterialsFee' => $before->keepsMaterialsFee !== $after->keepsMaterialsFee,
        ];

        return array_keys(array_filter($changed));
    }

    /**
     * The refusal of a private event published, or a published one made private.
     *
     * @param  string  $words  What the person reads.
     * @param  string  $field  The field at fault.
     */
    private static function privateNotPublished(string $words, string $field): Refusal
    {
        return new Refusal(RefusalCode::PrivateNotPublished, $words, 'A private event is never published, and a published event is never made private.', [$field => $words]);
    }

    /**
     * An event locked for a change, read again under the lock.
     *
     * @param  Event  $event  The event.
     */
    private static function lock(Event $event): Event
    {
        return Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
    }
}
