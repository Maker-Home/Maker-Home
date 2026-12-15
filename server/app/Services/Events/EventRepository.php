<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\Access\UnlockChanges;
use App\Contracts\ActorContext;
use App\Contracts\Events\AreaRepository;
use App\Contracts\Events\CourseInstructorList;
use App\Contracts\Events\CourseRepository;
use App\Contracts\Events\EventAttendance;
use App\Contracts\Events\EventCategoryRepository;
use App\Contracts\Events\RecordedTimesRemoval;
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
use App\Models\Events\EventArea;
use App\Models\Events\EventCategoryLink;
use App\Models\People\Person;
use App\Services\Courses\CourseCertifications;
use App\Services\EventChangeRequests\PendingChangeRequests;
use App\Services\Items\ListedItems;
use App\Support\Api\RequestMemo;
use App\Support\Api\StandardRefusals;
use App\Support\Events\AgeLines;
use App\Support\Events\BookedArea;
use App\Support\Events\BookedAreaInput;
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
use App\Support\Events\EventTimes;
use App\Support\Events\EventTimesInput;
use App\Support\Events\GuestRule;
use App\Support\Events\PricingLevelDetails;
use App\Support\Events\PricingLevelInput;
use App\Support\Events\Spans;
use App\Support\Events\TimeSpan;
use App\Support\Events\WhoCanCome;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The events (docs/design.md EVT-1, EVT-5, EVT-8, EVT-12, EVT-15, EVT-25, EVT-26,
 * EVT-28, EVT-29, AGE-4, AGR-4): the one place an event is made, changed, given its times and place,
 * published and canceled, and found. Who may do so is the permission function's; each change is audited.
 *
 * An event is made a draft, or a private event. What the call leaves out is filled from a previous event
 * where one is named, and a general event begins with a copy of that event's picture ({@see EventPictures});
 * a class's picture is its course's, so a class copies none, and a draft given a course loses its own. A class's title, text, categories, who can come, whether agreements are asked, its prices, its
 * materials fee and its seats are its course's and are never written on it: a call that sends
 * one for a class is refused with `setOnTheCourse`, and they are read from the course at each moment
 * ({@see EventRules}), so a change on the course holds for every class of it at once, until the class is
 * over or canceled and keeps what it ran at ({@see ClassRecords}), which nothing here changes. A general event
 * states its own; a draft given a course drops them, and a draft made general takes its course's as its
 * own where the call sends none. An event has one start and one end. A new event sent with no end ends a
 * length after its start: a class's course's as it is at that moment, else the previous event's. An event's course is named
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
 * An event in areas books its areas, one or more, in order, each held for the whole event or for a part
 * of it ({@see EventArea}); its calendar place is the first area it books, worked out at each read. Every
 * event that is not canceled holds its areas, each for its part, a draft's and a private event's too (R396). Two events in one area at the same time are a
 * double booking, warned of and never refused: a save that would overlap, in an area it names, another
 * event's span in that same area is answered `areaClash`, naming the other event and its time, and saves
 * nothing, unless the caller says to save it anyway, when it is saved as it is and the double booking
 * stands. The check is {@see Spans}, made under a lock on each area's row taken in row-key order, so of
 * two saves at once one waits for the other and then sees it. Two events clash only where they name the
 * same area: one in a shop does not hold the building it is in, nor one in the building a shop inside it.
 * Two spans that only touch do not clash, and the spans of one save never clash with each other, so an area
 * named twice on an event, or two overlapping parts, are saved as named. An event online or elsewhere
 * holds no area.
 *
 * Its state is worked out from its moments ({@see Event::state()}). A published event is never taken back
 * or made private: it is canceled, with a reason. A move after publishing keeps its moment and its reason.
 * The hooks `event.published`, `event.changed`, with the fields that changed, and `event.canceled` are
 * announced for a published event alone, in the transaction that made the change.
 *
 * An import run brings an event through {@see bring()} alone (MIG-6): the checks of a new event, and of
 * publishing it where it is brought published, made with its instructors and the import's own published
 * state whether it is over or not. Its work is the import's, so nothing is announced for it (MIG-22).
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
     * @param  EventAttendance  $attendance  Whether an event holds attendance, so its times are not moved.
     * @param  PendingChangeRequests  $changeRequests  Withdraws an instructor's request waiting on an event moved or canceled.
     * @param  RecordedTimesRemoval  $removal  Removes what is recorded of a class before it is given another start.
     * @param  EventPictures  $pictures  Copies a previous event's picture to the event started from it.
     * @param  ActorContext  $actors  Who acts, since only an import run brings an event.
     * @param  RequestMemo  $memo  Keeps each event's areas for a request that only reads, so the answer and the checks of registering read them once.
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
        private EventAttendance $attendance,
        private PendingChangeRequests $changeRequests,
        private RecordedTimesRemoval $removal,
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
     * @param  EventTimesInput  $times  Its start, its end and the areas it books.
     * @param  bool  $allowDoubleBooking  Whether it is saved all the same at a time an area it books is held.
     * @param  ?\Closure(): bool  $readsEveryEvent  For a double booking, whether the person who saves may read every event, asked only where the other event is one they may not otherwise read; null to name every event, for an admin's own operations.
     * @param  ?EventAccess  $access  What its registrations open, its places found and reached; null for its course's, the previous event's, else what a new arrangement starts with.
     * @return Event|Refusal A refusal: `unknownReference` naming the field for a previous event, a
     *                       category, a course or an area that is not on record or is retired;
     *                       `currencyRefused` naming the price of a level in another currency than
     *                       the organization's; `invalidArgument` naming a level's name missing where there
     *                       are several, or given twice; `ageBandUnknown` naming `whoCanCome.ageLines`;
     *                       `setOnTheCourse` naming each fact of its course sent for a class; `invalidArgument`
     *                       naming the field for a general event with no title or no category, an end left
     *                       out with nothing to take it from, an event in areas that names none, or of
     *                       another place that names one, or a part of an area outside the event;
     *                       `areaClash` for a time an area it books is held, unless a double booking is
     *                       allowed; `unavailable` where the previous event's picture cannot be read or kept
     *                       again now.
     */
    public function create(EventInput $input, ?Event $from, ?EventPlaceInput $place, EventTimesInput $times, bool $allowDoubleBooking = false, ?\Closure $readsEveryEvent = null, ?EventAccess $access = null): Event|Refusal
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
        $this->holdNamedAreas($times->areas);
        $resolvedPlace = $place !== null ? self::placeOf($place) : ($from !== null ? self::storedPlace($from) : null);
        $class = $facts->courseKey === null ? null : ($this->courses->getByKeys([$facts->courseKey])[$facts->courseKey] ?? null);
        // An end left out is a class's course's length after its start, else the previous event's length.
        $span = $this->spanOf($times, $class !== null ? $class->lengthSeconds : ($from === null ? null : self::lengthOf($from)), $class !== null);
        if ($span instanceof Refusal) {
            return $span;
        }
        // An event started from a previous one in areas, sent no place and no areas, books the previous one's
        // areas for the whole of it.
        $planned = $times->areas === [] && $place === null && $from !== null && $resolvedPlace?->type === EventPlaceType::Area
            ? $this->areasCopied($span, $from)
            : $this->plannedOf($span, $times->areas, $resolvedPlace?->type, []);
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
                $clash = $this->areaClashes(EventTimes::wantedByArea([$planned]), [], 'areas', $readsEveryEvent);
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
     * at once where it is brought published, a general event or a class, whether it is over or not, since
     * an event of the past is the history its registrations are brought to. One brought published is held
     * to what publishing asks of it ({@see lacksToPublish()}), a class's instructor among it, so a class is
     * published only with someone named to teach it (EVT-18). A refusal of any step writes nothing. A class
     * takes its course's access, but one brought published keeps no door unlocked (EVT-39). Only an import
     * run brings one.
     *
     * @param  EventInput  $input  Its facts as the import gives them.
     * @param  EventPlaceInput  $place  Where it is.
     * @param  EventTimesInput  $times  Its start, its end and the areas it books.
     * @param  bool  $published  Whether it is brought published; a draft otherwise.
     * @param  list<Person>  $instructors  Who teaches it, each once, eight at most; for a class, people on its course's list of instructors; none for nobody.
     * @return Event|Refusal A refusal as {@see create()} gives one for its facts, place and times,
     *                       `eventIncomplete`, as {@see publish()} gives it, for one brought published
     *                       that lacks what publishing it needs, or one {@see EventInstructors::set()}
     *                       gives for its instructors.
     *
     * @throws \LogicException When anyone but an import run acts.
     */
    public function bring(EventInput $input, EventPlaceInput $place, EventTimesInput $times, bool $published, array $instructors = []): Event|Refusal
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
        $span = $this->spanOf($times, $course?->lengthSeconds, $course !== null);
        if ($span instanceof Refusal) {
            return $span;
        }
        $planned = $this->plannedOf($span, $times->areas, $resolvedPlace->type, []);
        if ($planned instanceof Refusal) {
            return $planned;
        }
        if ($published) {
            $missing = self::lacksToPublish(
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
     * Give an event its times and its place: the one writer of either. What is not sent stays as it is: an
     * end left out keeps the event's length after a start sent, and the areas left out stay, each part
     * moved with the start. An event that holds attendance, a check-in or a no-show mark, keeps its start
     * and its end. A published event moved keeps the moment and the reason.
     *
     * @param  Event  $event  The event; it is given the stored values after the change.
     * @param  EventSchedule  $schedule  Its times, place and reason, each as sent.
     * @param  bool  $allowDoubleBooking  Whether it is saved all the same at a time an area it books is held.
     * @param  ?\Closure(): bool  $readsEveryEvent  For a double booking, whether the person who moves it may read every event, asked only where the other event is one they may not otherwise read; null to name every event, for an admin's own operations.
     * @return Event|Refusal A refusal: `eventCanceled`; `eventEnded` for an event that is over;
     *                       `invalidArgument` naming `reason` for a published event moved with none, or
     *                       the times or an area at fault; `unknownReference` naming an area not on record,
     *                       or retired and not booked by the event already; `attendanceTaken` naming
     *                       `startsAt` for an event that holds attendance given another start or end;
     *                       `areaClash`, unless a double booking is allowed.
     */
    public function schedule(Event $event, EventSchedule $schedule, bool $allowDoubleBooking = false, ?\Closure $readsEveryEvent = null): Event|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($event, $schedule, $allowDoubleBooking, $readsEveryEvent): Event|Refusal {
            $locked = self::lock($event);
            $this->holdNamedAreas($schedule->areas ?? []);
            $checked = $this->checkedSchedule($locked, $schedule);
            if ($checked instanceof Refusal) {
                return $checked;
            }
            [$place, $planned, $published] = $checked;
            $clash = $this->areaClashes(EventTimes::wantedByArea([$planned]), [$locked->id], 'areas', $readsEveryEvent);
            if ($clash !== null && ! $allowDoubleBooking) {
                return $clash;
            }
            $changed = $this->changedTimes($locked, $place, $planned);
            if (in_array('startsAt', $changed, true)) {
                // A start pressed for the old time is no start of the new one (INS-2).
                $this->removal->deleteForEvent($locked->id);
            }
            $locked->starts_at = CarbonImmutable::instance($planned->span->start);
            $locked->ends_at = CarbonImmutable::instance($planned->span->end);
            if (in_array('areas', $changed, true)) {
                self::writeAreas($locked, $planned->areas);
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
            if (array_intersect(['startsAt', 'endsAt'], $changed) !== []) {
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
     * @param  EventSchedule  $schedule  Its times, place and reason as they would stand.
     * @return array{0: bool, 1: EventTimes}|Refusal Whether it would change its times, its areas or its place, and
     *                                               its times as they would stand, an end left out worked out as
     *                                               {@see schedule()} works it out; a refusal as {@see schedule()}
     *                                               gives one, but `areaClash`.
     */
    public function wouldSchedule(Event $event, EventSchedule $schedule): array|Refusal
    {
        $stored = Event::query()->whereKey($event->id)->firstOrFail();
        $checked = $this->checkedSchedule($stored, $schedule);
        if ($checked instanceof Refusal) {
            return $checked;
        }
        [$place, $planned] = $checked;

        return [$this->changedTimes($stored, $place, $planned) !== [], $planned];
    }

    /**
     * The checks of giving an event its times and its place that come before its areas are asked: one
     * canceled or over, a published one moved with no reason, times at fault, an area at fault or not on
     * record, and an event that holds attendance given another start or end. Giving the event its times,
     * asking for a move and approving one all ask these, so each refuses alike.
     *
     * @param  Event  $event  The event as it is stored.
     * @param  EventSchedule  $schedule  Its times, place and reason, each as sent.
     * @return array{0: ?EventPlace, 1: EventTimes, 2: bool}|Refusal The place, the times with the areas as they would stand, and whether it is published; or a refusal as schedule() gives one.
     */
    private function checkedSchedule(Event $event, EventSchedule $schedule): array|Refusal
    {
        if ($event->canceled_at !== null) {
            return self::canceled();
        }
        if ($this->isOver($event)) {
            return self::ended();
        }
        $published = $event->state() === EventState::Published;
        if ($published && $schedule->reason === null) {
            return StandardRefusals::invalidArgument(['reason' => 'A published event says why it moves.']);
        }
        $place = $schedule->place === null ? self::storedPlace($event) : self::placeOf($schedule->place);
        $stored = $this->timesOf($event);
        $start = $schedule->startsAt ?? $stored->span->start;
        $end = $schedule->endsAt ?? ($schedule->startsAt === null ? $stored->span->end : $start->add($stored->span->start->diff($stored->span->end)));
        if ($end <= $start) {
            return StandardRefusals::invalidArgument([$schedule->endsAt === null ? 'startsAt' : 'endsAt' => 'An event ends after it starts.']);
        }
        $span = new TimeSpan($start, $end, $event->id);
        if ($schedule->areas !== null) {
            $planned = $this->plannedOf($span, $schedule->areas, $place?->type, array_map(static fn (BookedArea $area): int => $area->areaKey, $stored->areas));
            if ($planned instanceof Refusal) {
                return $planned;
            }
        } else {
            $planned = $this->keptAreas($span, $stored, $place?->type);
            if ($planned instanceof Refusal) {
                return $planned;
            }
        }
        $moved = $start != $stored->span->start || $end != $stored->span->end;
        if ($moved && $this->attendance->listWithAttendance([$event->id]) !== []) {
            return new Refusal(
                RefusalCode::AttendanceTaken,
                'People are checked in or marked no-shows at this event, so its time is not changed.',
                'The event holds attendance and is sent with another start or end.',
                ['startsAt' => 'It holds attendance and keeps its time.'],
            );
        }

        return [$place, $planned, $published];
    }

    /**
     * The areas an event keeps where none are sent: those it books, each part moved as far as its start
     * moves, for an event in areas; none for another place.
     *
     * @param  TimeSpan  $span  Its times as they would stand.
     * @param  EventTimes  $stored  Its times and areas as they stand.
     * @param  ?EventPlaceType  $type  The type of its place as it would stand; null for none.
     * @return EventTimes|Refusal A refusal with code `invalidArgument` naming `areas` for an event in areas
     *                            that books none, or a part that would lie outside the event.
     */
    private function keptAreas(TimeSpan $span, EventTimes $stored, ?EventPlaceType $type): EventTimes|Refusal
    {
        if ($type !== EventPlaceType::Area) {
            return new EventTimes($span);
        }
        if ($stored->areas === []) {
            return StandardRefusals::invalidArgument(['areas' => 'Name the area it is held in.']);
        }
        $distance = $stored->span->start->diff($span->start);
        $areas = [];
        foreach ($stored->areas as $area) {
            $moved = $area->moved(static fn (\DateTimeImmutable $moment): \DateTimeImmutable => $moment->add($distance));
            if ($moved->startsAt !== null && $moved->endsAt !== null && ($moved->startsAt < $span->start || $moved->endsAt > $span->end)) {
                return StandardRefusals::invalidArgument(['areas' => 'A part of an area would lie outside the event: send its areas.']);
            }
            $areas[] = $moved;
        }

        return new EventTimes($span, $areas);
    }

    /**
     * The API's names of what giving an event some times and a place changes: `startsAt`, `endsAt`, `areas`
     * and `place`, each where it differs.
     *
     * @param  Event  $event  The event as it is stored.
     * @param  ?EventPlace  $place  Its place as it would stand.
     * @param  EventTimes  $planned  Its times and areas as they would stand.
     * @return list<string>
     */
    private function changedTimes(Event $event, ?EventPlace $place, EventTimes $planned): array
    {
        $stored = $this->timesOf($event);
        $samePlace = $place === null ? $event->place_type === null : $place->sameAs(self::storedPlace($event));
        $sameAreas = count($stored->areas) === count($planned->areas) && array_filter(array_keys($stored->areas), static fn (int $index): bool => ! $stored->areas[$index]->sameAs($planned->areas[$index])) === [];

        return array_keys(array_filter([
            'startsAt' => $stored->span->start != $planned->span->start,
            'endsAt' => $stored->span->end != $planned->span->end,
            'areas' => ! $sameAreas,
            'place' => ! $samePlace,
        ]));
    }

    /**
     * Set what an event's registrations open, whole: its areas, its tools with whether each waits for an
     * instructor, the window around the event and whether an outside door waits. A setting that changes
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
     *                       `eventEnded` for an event that has ended; `eventIncomplete` naming each thing
     *                       missing: a place, for a class an instructor (EVT-18), and where a person
     *                       registers here, a member's price and, unless it is for members, a nonmember's,
     *                       read as {@see EventRules} reads them, a class's from its course.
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
                if ($this->isOver($locked)) {
                    return self::ended();
                }
                $rules = $this->rules->one($locked);
                $taught = $locked->course_id === null || ($this->instructors->of([$locked])[$locked->id] ?? []) !== [];
                $missing = self::lacksToPublish($locked->place_type !== null, $taught, $locked->registration, $rules->whoCanCome->audience, $rules->offered(), $locked->course_id !== null);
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
     * reads: a place, for a class an instructor (EVT-18), and where a person registers here, for each
     * pricing level offered a member's price and, unless it is for members, a nonmember's. An event as it
     * would stand is asked too, as an import asks it before it changes a published event still to come.
     *
     * @param  bool  $hasPlace  Whether it has a place.
     * @param  bool  $taught  Whether someone teaches it, as a class needs; true for a general event.
     * @param  EventRegistration  $registration  How a person comes.
     * @param  EventAudience  $audience  Who it is for: a class's course's.
     * @param  list<PricingLevelDetails|PricingLevelInput>  $levels  The pricing levels offered, in order: a class's course's.
     * @param  bool  $class  Whether it is a class, whose prices are set on its course.
     * @return array<string, string>
     */
    public static function lacksToPublish(bool $hasPlace, bool $taught, EventRegistration $registration, EventAudience $audience, array $levels, bool $class): array
    {
        $missing = [];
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
     * Cancel an event, with a reason: it frees its areas, and a published one stays on the calendar,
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
                if ($this->isOver($locked)) {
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
     * @param  EventTimes  $times  Its start and end, and the areas it books.
     * @param  ?int  $firstOfRun  The row key of the first event of its run, for a repeat.
     * @param  bool  $published  Whether it is published as it is made.
     * @param  EventAccess  $access  What its registrations open, its places found.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function make(EventDetails $facts, ?EventPlace $place, EventTimes $times, ?int $firstOfRun, bool $published, EventAccess $access): Event
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('An event is made inside a transaction.');
        }
        $event = new Event([
            'first_of_run_event_id' => $firstOfRun,
            'published_at' => $published ? CarbonImmutable::instance($this->days->now()) : null,
            'starts_at' => CarbonImmutable::instance($times->span->start),
            'ends_at' => CarbonImmutable::instance($times->span->end),
        ]);
        // A new event's pricing levels are its own, so a level given by another record's id is a copy of it.
        $facts = $facts->asCopy(true);
        $this->writeDetails($event, $facts);
        self::writePlace($event, $place);
        self::writeAccess($event, $access);
        $event->save();
        $this->writeTies($event, $facts);
        $this->writeAccessPlaces($event, $access);
        self::writeAreas($event, $times->areas);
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
     * an event naming that same area, for its part, else for the event: an area above or inside it is
     * another. The refusal names the other event to a person who may read it, and gives only its times and
     * the area to one who may not, as for a draft or a private use of the area (EVT-25): a published event
     * that is not private is read by anyone, and any other by a person who may read every event.
     *
     * @param  array<int, list<TimeSpan>>  $wantedByArea  The spans wanted in each area, by the area's row key, each with its holder.
     * @param  list<int>  $except  The row keys of the events whose own areas are not counted, which a change of several events moves together; empty for none.
     * @param  string  $field  The field the refusal names.
     * @param  ?\Closure(): bool  $readsEveryEvent  Whether the person who saves may read every event, asked only where the other event is a draft or private; null to name every event.
     * @return ?Refusal A refusal with code `areaClash` naming the area, the other event, where it may be read, and its time; null for none.
     *
     * @throws \LogicException When a key names no area, which an event area's foreign key rules out.
     */
    public function areaClashes(array $wantedByArea, array $except, string $field, ?\Closure $readsEveryEvent = null): ?Refusal
    {
        $wantedByArea = array_filter($wantedByArea, static fn (array $wanted): bool => $wanted !== []);
        ksort($wantedByArea);
        foreach (array_keys($wantedByArea) as $areaKey) {
            if (! $this->areas->lockForUpdate($areaKey)) {
                throw new \LogicException('An event names an area that is on record.');
            }
        }
        foreach ($wantedByArea as $areaKey => $wanted) {
            $from = min(array_map(static fn (TimeSpan $span): \DateTimeImmutable => $span->start, $wanted));
            $until = max(array_map(static fn (TimeSpan $span): \DateTimeImmutable => $span->end, $wanted));
            $query = $this->connections->connection()->table('event_areas')
                ->join('events', 'events.id', '=', 'event_areas.event_id')
                ->where('event_areas.area_id', $areaKey)
                ->where('events.place_type', EventPlaceType::Area->value)
                ->whereNull('events.canceled_at')
                ->whereRaw('COALESCE(event_areas.starts_at, events.starts_at) < ?', [CarbonImmutable::instance($until)->format('Y-m-d H:i:s.uP')])
                ->whereRaw('COALESCE(event_areas.ends_at, events.ends_at) > ?', [CarbonImmutable::instance($from)->format('Y-m-d H:i:s.uP')])
                ->orderBy('event_areas.id')
                ->selectRaw('events.id AS event_key, COALESCE(event_areas.starts_at, events.starts_at) AS held_from, COALESCE(event_areas.ends_at, events.ends_at) AS held_until');
            if ($except !== []) {
                $query->whereNotIn('events.id', $except);
            }
            $held = [];
            foreach ($query->get() as $row) {
                $held[] = new TimeSpan(CarbonImmutable::parse((string) $row->held_from)->toDateTimeImmutable(), CarbonImmutable::parse((string) $row->held_until)->toDateTimeImmutable(), (int) $row->event_key);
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
     * @param  TimeSpan  $other  The span it clashes with, held by an event's row key, or by another span of the same change.
     * @param  string  $field  The field the refusal names.
     * @param  ?\Closure(): bool  $readsEveryEvent  Whether the person who saves may read every event; null to name every event.
     */
    private function clashRefusal(int $areaKey, TimeSpan $other, string $field, ?\Closure $readsEveryEvent): Refusal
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
            default => 'another of these events',
        };
        $words = ($area === null ? 'That area' : $area->name).' is held then by '.$what.', from '.$this->shown($other->start).' to '.$this->shown($other->end).'.';

        return new Refusal(RefusalCode::AreaClash, $words, 'An event overlaps another the area is held for: '.$words, [$field => $words]);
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
     * The areas each of some events books, in the order named, in one statement however many events there
     * are, kept for a request that only reads.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, list<BookedArea>> By the events' row keys; an event that books none is left out.
     */
    public function areasOf(array $events): array
    {
        if ($events === []) {
            return [];
        }
        $keys = array_values(array_unique(array_map(static fn (Event $event): int => $event->id, $events)));

        return $this->memo->many(self::class.'::areasOf', $keys, function (array $missing): array {
            $areas = [];
            $rows = $this->connections->connection()->table('event_areas')
                ->whereIn('event_id', $missing)
                ->orderBy('event_id')
                ->orderBy('position')
                ->get(['event_id', 'area_id', 'starts_at', 'ends_at']);
            foreach ($rows as $row) {
                $areas[(int) $row->event_id][] = new BookedArea(
                    (int) $row->area_id,
                    $row->starts_at === null ? null : CarbonImmutable::parse((string) $row->starts_at)->toDateTimeImmutable(),
                    $row->ends_at === null ? null : CarbonImmutable::parse((string) $row->ends_at)->toDateTimeImmutable(),
                );
            }

            return $areas;
        });
    }

    /**
     * An event's times as they stand: its span, held by its row key, and the areas it books.
     *
     * @param  Event  $event  The event.
     */
    public function timesOf(Event $event): EventTimes
    {
        return new EventTimes(new TimeSpan($event->starts_at->toDateTimeImmutable(), $event->ends_at->toDateTimeImmutable(), $event->id), $this->areasOf([$event])[$event->id] ?? []);
    }

    /**
     * The calendar place's area of some events (EVT-25): the first area each books.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, int> The area's row key by the event's row key; an event in no area, or that books none, is left out.
     */
    public function firstAreasOf(array $events): array
    {
        $events = array_values(array_filter($events, static fn (Event $event): bool => $event->place_type === EventPlaceType::Area));
        $first = [];
        foreach ($this->areasOf($events) as $eventKey => $named) {
            $first[$eventKey] = $named[0]->areaKey;
        }

        return $first;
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
     * Whether an event has started: its start is now or past.
     *
     * @param  Event  $event  The event.
     */
    public function hasStarted(Event $event): bool
    {
        return $event->starts_at <= $this->days->now();
    }

    /**
     * Whether an event is over: its end is now or past.
     *
     * @param  Event  $event  The event.
     */
    public function isOver(Event $event): bool
    {
        return $event->ends_at <= $this->days->now();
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
        return new Refusal(RefusalCode::EventEnded, 'This event is over.', 'The event has ended.');
    }

    /**
     * An event's length: its end less its start, in seconds.
     *
     * @param  Event  $event  The event.
     */
    public static function lengthOf(Event $event): int
    {
        return $event->ends_at->getTimestamp() - $event->starts_at->getTimestamp();
    }

    /**
     * A moment as an admin reads it: the day and time where the organization is.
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
        return new EventDetails(null, '', [], null, new WhoCanCome(EventAudience::Everyone, new AgeLines([])), true, false, null, EventRegistration::Here, null, [PricingLevelInput::blank()],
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

        return new EventDetails($facts->title, $facts->description, $facts->categoryKeys, $facts->courseKey, $facts->whoCanCome, $facts->agreementsAsked, $facts->private, null, $facts->registration, $facts->seats, $facts->pricingLevels, $facts->cancelHoursBefore, $facts->cancellationFeePercent, $facts->registrationClosesHoursBefore, $facts->guestLimit,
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

        return new EventDetails(null, null, [], $course->key, null, null, $base->private, $base->note, $base->registration, null, [], $terms->cancelHoursBefore ?? $base->cancelHoursBefore,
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
     * Take the areas an event names for update before they are read, after the event's own row, in row-key
     * order, so a save that puts an event in an area being retired waits for the retiring and then reads the
     * area retired (ACC-29). An area not on record takes no lock.
     *
     * @param  list<BookedAreaInput>  $areas  The areas as sent.
     */
    private function holdNamedAreas(array $areas): void
    {
        $keys = [];
        foreach ($areas as $area) {
            $found = $this->areas->find($area->areaId);
            if ($found !== null) {
                $keys[$found->key] = $found->key;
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
     * An event's times with its areas resolved (EVT-25): an event in areas names one or more, an event of
     * another place, or of none, names none; a part is given whole or not at all, and lies inside the event;
     * parts may overlap, need not fill the event, and an area may be named twice. An area not on record, or
     * retired, is refused, unless the event books it already.
     *
     * @param  TimeSpan  $span  Its start and end.
     * @param  list<BookedAreaInput>  $sent  The areas as sent, whose order names the field at fault.
     * @param  ?EventPlaceType  $type  The type of the event's place; null for none yet.
     * @param  list<int>  $held  The row keys of the areas the event books already.
     * @return EventTimes|Refusal A refusal: `invalidArgument` naming `areas`, or a part's `startsAt` or
     *                            `endsAt`; `unknownReference` naming an area's `areaId`.
     */
    private function plannedOf(TimeSpan $span, array $sent, ?EventPlaceType $type, array $held): EventTimes|Refusal
    {
        if ($type === EventPlaceType::Area && $sent === []) {
            return StandardRefusals::invalidArgument(['areas' => 'Name the area it is held in.']);
        }
        if ($type !== EventPlaceType::Area && $sent !== []) {
            return StandardRefusals::invalidArgument(['areas' => 'Only an event held in an area names areas.']);
        }
        $found = [];
        $areas = [];
        foreach ($sent as $position => $area) {
            $field = "areas.{$position}";
            if (($area->startsAt === null) !== ($area->endsAt === null)) {
                return StandardRefusals::invalidArgument([$field.($area->startsAt === null ? '.startsAt' : '.endsAt') => 'Give both the start and the end of the part, or neither for the whole event.']);
            }
            if ($area->startsAt !== null && $area->endsAt !== null) {
                if ($area->endsAt <= $area->startsAt) {
                    return StandardRefusals::invalidArgument([$field.'.endsAt' => 'A part ends after it starts.']);
                }
                if ($area->startsAt < $span->start) {
                    return StandardRefusals::invalidArgument([$field.'.startsAt' => 'A part starts inside its event.']);
                }
                if ($area->endsAt > $span->end) {
                    return StandardRefusals::invalidArgument([$field.'.endsAt' => 'A part ends inside its event.']);
                }
            }
            $facts = $found[$area->areaId] ??= $this->areas->find($area->areaId) ?? false;
            if ($facts === false || ($facts->retired && ! in_array($facts->key, $held, true))) {
                return self::unknown("{$field}.areaId", 'No area that is not retired has that id.');
            }
            $areas[] = new BookedArea($facts->key, $area->startsAt, $area->endsAt);
        }

        return new EventTimes($span, $areas);
    }

    /**
     * The areas a previous event books, each for the whole of a new event's span (EVT-25, R412).
     *
     * @param  TimeSpan  $span  The new event's start and end.
     * @param  Event  $from  The previous event.
     * @return EventTimes|Refusal A refusal: `invalidArgument` naming `areas` where it books none;
     *                            `unknownReference` naming `areas` where one is retired.
     */
    private function areasCopied(TimeSpan $span, Event $from): EventTimes|Refusal
    {
        $keys = array_map(static fn (BookedArea $area): int => $area->areaKey, $this->areasOf([$from])[$from->id] ?? []);
        if ($keys === []) {
            return StandardRefusals::invalidArgument(['areas' => 'Name the area it is held in.']);
        }
        foreach ($this->areas->getByKeys($keys) as $area) {
            if ($area->retired) {
                return self::unknown('areas', 'An area the previous event is held in is retired: send areas.');
            }
        }

        return new EventTimes($span, array_map(static fn (int $key): BookedArea => new BookedArea($key), $keys));
    }

    /**
     * Write an event's areas whole, in the order named: its rows are removed and written again, so their
     * order never trips the unique position.
     *
     * @param  Event  $event  The event, saved.
     * @param  list<BookedArea>  $areas  Its areas.
     */
    private static function writeAreas(Event $event, array $areas): void
    {
        foreach (EventArea::query()->where('event_id', $event->id)->orderBy('position')->get()->all() as $row) {
            $row->delete();
        }
        foreach ($areas as $index => $area) {
            (new EventArea([
                'event_id' => $event->id,
                'area_id' => $area->areaKey,
                'position' => $index + 1,
                'starts_at' => $area->startsAt === null ? null : CarbonImmutable::instance($area->startsAt),
                'ends_at' => $area->endsAt === null ? null : CarbonImmutable::instance($area->endsAt),
            ]))->save();
        }
    }

    /**
     * An event's start and end as sent, its end worked out where it is left out.
     *
     * @param  EventTimesInput  $times  The times sent.
     * @param  ?int  $lengthSeconds  The length an end left out takes: a class's course's, or a previous event's; null for none.
     * @param  bool  $class  Whether the event is a class, whose length is its course's.
     * @return TimeSpan|Refusal A refusal with code `invalidArgument` naming `endsAt` for an end left out
     *                          with no length to take it from, or one not after the start.
     */
    private function spanOf(EventTimesInput $times, ?int $lengthSeconds, bool $class): TimeSpan|Refusal
    {
        $end = $times->endsAt;
        if ($end === null) {
            if ($lengthSeconds === null) {
                return StandardRefusals::invalidArgument(['endsAt' => $class ? 'Give its end: its course has no duration to take it from.' : 'Give its end.']);
            }
            $end = $times->startsAt->modify("+{$lengthSeconds} seconds");
        }
        if ($end <= $times->startsAt) {
            return StandardRefusals::invalidArgument(['endsAt' => 'An event ends after it starts.']);
        }

        return new TimeSpan($times->startsAt, $end);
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
