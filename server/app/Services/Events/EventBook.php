<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\EventGround\CourseBook;
use App\Contracts\EventGround\EventCategoryBook;
use App\Contracts\EventGround\RoomBook;
use App\Contracts\HookAnnouncer;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventState;
use App\Models\Events\Event;
use App\Models\Events\EventAccessArea;
use App\Models\Events\EventAccessTool;
use App\Models\Events\EventAgeLine;
use App\Models\Events\EventCategoryLink;
use App\Models\Events\EventMeeting;
use App\Services\EventGround\AgeLineCheck;
use App\Support\Api\StandardRefusals;
use App\Support\EventGround\AgeLines;
use App\Support\EventGround\CourseFacts;
use App\Support\EventGround\EventAccess;
use App\Support\EventGround\EventTermsSettings;
use App\Support\EventGround\WhoCanCome;
use App\Support\Events\EventFacts;
use App\Support\Events\EventInput;
use App\Support\Events\EventPlace;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\EventRuleSet;
use App\Support\Events\EventSchedule;
use App\Support\Events\GuestRule;
use App\Support\Events\MeetingInput;
use App\Support\Events\MeetingSpan;
use App\Support\Events\Spans;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * The events and their meetings (docs/design.md EVT-1, EVT-5, EVT-8, EVT-12, EVT-15, EVT-25, EVT-26,
 * EVT-28, EVT-29, AGE-4, AGR-4): the one place an event is made, changed, given its times and place,
 * published and canceled, and found. Who may do so is the permission function's; each change is audited.
 *
 * An event is made a draft, or a private event. What the call leaves out is filled from a previous event
 * where one is named, else from its course: a class takes its course's usual arrangements, the prices, the
 * materials fee, the length and the seats, which are then its own, and a later change to them on the course
 * changes no event (R392). A class's title, text, categories, who can come and the waiver are its course's
 * and are never written on it: a call that sends one for a class is refused with `setOnTheCourse`, and they
 * are read from the course ({@see EventRules}). A general event states its own. An event's course is named
 * when it is made and changes only while it is not published. Its facts are kept consistent with how a
 * person comes ({@see EventFacts::settled()}). A new event names no retired room, category or course; a
 * change keeps one the event names already.
 *
 * What its registrations open (EVT-34) is taken when it is made: a previous event's where one is named, else
 * a class's course's usual arrangement, else what a new arrangement starts with, and a repeat takes its
 * event's (R392, R412). It is then the event's own, changed only by {@see setAccess()}, and a later change
 * on the course changes no event. Its places come here found and reached by the caller; nothing here
 * decides who may enter.
 *
 * Every meeting of every event that is not canceled holds its room, a draft's and a private event's too. A
 * save that would overlap another event's meeting in that room is refused with `roomClash`, naming the
 * other event and its time, and saves nothing: the check is {@see Spans}, made under a lock on the room, so
 * of two saves at once one waits for the other and then sees it. Two meetings that only touch do not
 * clash. An event online or elsewhere holds no room.
 *
 * Its state is worked out from its moments ({@see Event::state()}). A published event is never taken back
 * or made private: it is canceled, with a reason. A move after publishing keeps its moment and its reason.
 * The hooks `event.published`, `event.changed`, with the fields that changed, and `event.canceled` are
 * announced for a published event alone, in the transaction that made the change.
 */
final readonly class EventBook
{
    /** The fewest and most categories an event names. */
    public const int MOST_CATEGORIES = 8;

    /** The prefix of the lock a room is held under while a save checks it. */
    private const string ROOM_LOCK = 'events.room.';

    /** How long a save waits for another save of the room. */
    private const float ROOM_LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  NamedLock  $locks  The lock on a room.
     * @param  RoomBook  $rooms  The rooms.
     * @param  EventCategoryBook  $categories  The categories.
     * @param  CourseBook  $courses  The courses.
     * @param  AgeLineCheck  $ageLines  Checks age lines against the bands.
     * @param  HookAnnouncer  $hooks  Announces a published event's changes.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  EventDays  $days  The time now, and a moment's day and time where the organization is.
     * @param  EventRules  $rules  What an event is and who can come, a class's from its course.
     */
    public function __construct(
        private ConnectionInterface $database,
        private NamedLock $locks,
        private RoomBook $rooms,
        private EventCategoryBook $categories,
        private CourseBook $courses,
        private AgeLineCheck $ageLines,
        private HookAnnouncer $hooks,
        private SettingsReader $settings,
        private EventDays $days,
        private EventRules $rules,
    ) {}

    /**
     * Make an event: a draft, or a private event.
     *
     * @param  EventInput  $input  Its facts as sent.
     * @param  ?string  $fromEventId  The public id of a previous event it starts from; null for none.
     * @param  ?EventPlaceInput  $place  Where it is; null to take the previous event's, or none.
     * @param  list<MeetingInput>  $meetings  Its meetings; none for none yet.
     * @return Event|Refusal A refusal: `unknownReference` naming the field for a previous event, a
     *                       category, a course or a room that is not on record or is retired;
     *                       `currencyRefused` naming the price in another currency than the
     *                       organization's; `ageBandUnknown` naming `whoCanCome.ageLines`;
     *                       `setOnTheCourse` naming each fact of its course sent for a class; `malformed`
     *                       naming the field for a general event with no title or no category, a meeting
     *                       with no end and nothing to take it from, or meetings that overlap; `roomClash`
     *                       for a meeting at a time its room is held.
     */
    public function create(EventInput $input, ?string $fromEventId, ?EventPlaceInput $place, array $meetings): Event|Refusal
    {
        $from = null;
        if ($fromEventId !== null) {
            $from = $this->find($fromEventId);
            if ($from === null) {
                return self::unknown('fromEventId', 'No event has that id.');
            }
        }
        $base = $from !== null ? $this->startedFrom($from) : $this->blank();
        $access = null;
        if ($input->has('courseId') && $input->courseId !== null) {
            $course = $this->courses->find($input->courseId);
            if ($course === null || $course->retired) {
                return self::unknown('courseId', 'No course in use has that id.');
            }
            $base = self::fromCourse($base, $course, $from === null);
            $access = $from === null ? $course->access : null;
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
        $resolvedPlace = $place !== null ? $this->placeOf($place, null) : ($from !== null ? self::storedPlace($from) : null);
        if ($resolvedPlace instanceof Refusal) {
            return $resolvedPlace;
        }
        if ($place === null && $resolvedPlace !== null && $resolvedPlace->roomKey !== null && ($this->rooms->byKeys([$resolvedPlace->roomKey])[$resolvedPlace->roomKey] ?? null)?->retired !== false) {
            return self::unknown('place.roomId', 'The previous event\'s room is deleted: send a place.');
        }
        $spans = $this->spansOf($meetings, $facts->lengthSeconds);
        if ($spans instanceof Refusal) {
            return $spans;
        }

        return $this->database->transaction(function () use ($facts, $resolvedPlace, $spans, $access): Event|Refusal {
            $clash = $resolvedPlace?->roomKey !== null ? $this->roomClash($resolvedPlace->roomKey, array_map(static fn (array $span): MeetingSpan => $span[1], $spans), null, 'meetings') : null;
            if ($clash !== null) {
                return $clash;
            }

            return $this->make($facts, $resolvedPlace, array_map(static fn (array $span): MeetingSpan => $span[1], $spans), null, false, $access);
        });
    }

    /**
     * Change an event's facts: everything but its times and its place. A change that changes nothing writes
     * nothing.
     *
     * @param  Event  $event  The event; it is given the stored values after the change.
     * @param  EventInput  $input  What changes.
     * @return Event|Refusal A refusal: `eventCanceled` for a canceled event; `privateNotPublished` for a
     *                       published event made private; `courseFixed` for a published event given another
     *                       course; and those of {@see create()} for its facts.
     */
    public function change(Event $event, EventInput $input): Event|Refusal
    {
        return $this->database->transaction(function () use ($event, $input): Event|Refusal {
            $locked = self::lock($event);
            if ($locked->canceled_at !== null) {
                return self::canceled();
            }
            if ($input->private === true && $locked->published_at !== null) {
                return self::privateNotPublished('A published event is never made private: cancel it instead.', 'private');
            }
            $before = $this->factsOf($locked);
            $after = $this->applied($before, $input, $before, $locked);
            if ($after instanceof Refusal) {
                return $after;
            }
            $changed = self::changedFields($before, $after);
            if ($changed !== []) {
                $this->writeFacts($locked, $after);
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
     * Give an event its times and its place: the one writer of either. A meeting sent with the id of one the
     * event has moves that one, keeping its row; one sent with no id is new; one the event has that is not
     * sent is removed. A published event moved keeps the moment and the reason.
     *
     * @param  Event  $event  The event; it is given the stored values after the change.
     * @param  EventSchedule  $schedule  Its meetings, place and reason.
     * @return Event|Refusal A refusal: `eventCanceled`; `eventEnded` for an event that is over;
     *                       `malformed` naming `reason` for a published event moved with none, or a
     *                       meeting at fault; `unknownReference` naming the room or a meeting the event
     *                       does not have; `roomClash`.
     */
    public function schedule(Event $event, EventSchedule $schedule): Event|Refusal
    {
        return $this->database->transaction(function () use ($event, $schedule): Event|Refusal {
            $locked = self::lock($event);
            if ($locked->canceled_at !== null) {
                return self::canceled();
            }
            $existing = $this->meetingsOf([$locked])[$locked->id] ?? [];
            if ($this->isOver($existing)) {
                return self::ended();
            }
            $published = $locked->state() === EventState::Published;
            if ($published && $schedule->reason === null) {
                return StandardRefusals::malformed(['reason' => 'A published event says why it moves.']);
            }
            $place = $this->placeOf($schedule->place, self::storedPlace($locked)?->roomKey);
            if ($place instanceof Refusal) {
                return $place;
            }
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
                return StandardRefusals::malformed(['meetings' => 'A meeting is sent once.']);
            }
            $spans = $this->spansOf($schedule->meetings, $locked->length_seconds);
            if ($spans instanceof Refusal) {
                return $spans;
            }
            if ($place->roomKey !== null) {
                $clash = $this->roomClash($place->roomKey, array_map(static fn (array $span): MeetingSpan => $span[1], $spans), $locked->id, 'meetings');
                if ($clash !== null) {
                    return $clash;
                }
            }
            $changed = [];
            if (! $place->sameAs(self::storedPlace($locked))) {
                $changed[] = 'place';
            }
            if ($this->writeMeetings($locked, $spans, $byId)) {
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
            if ($changed !== [] && $published) {
                $this->hooks->announce(HookName::EventChanged, ['eventId' => $locked->public_id], $changed);
            }
            $event->setRawAttributes($locked->getAttributes(), true);

            return $event;
        });
    }

    /**
     * Set what an event's registrations open, whole: its areas, its tools with whether each waits for an
     * instructor, the window around each meeting and whether an outside door waits. A setting that changes
     * nothing writes nothing.
     *
     * @param  Event  $event  The event; it is given the stored values after the change.
     * @param  EventAccess  $access  What they open from now, its places found and reached.
     * @return Event|Refusal A refusal with code `eventCanceled` for a canceled event.
     */
    public function setAccess(Event $event, EventAccess $access): Event|Refusal
    {
        return $this->database->transaction(function () use ($event, $access): Event|Refusal {
            $locked = self::lock($event);
            if ($locked->canceled_at !== null) {
                return self::canceled();
            }
            if (! $access->sameAs($this->accessOf([$locked])[$locked->id])) {
                self::writeAccess($locked, $access);
                if ($locked->isDirty()) {
                    $locked->save();
                }
                $this->writeAccessPlaces($locked, $access);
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
        foreach (EventAccessArea::query()->whereIn('event_id', array_keys($areas))->orderBy('id')->get()->all() as $row) {
            $areas[$row->event_id][] = $row->area_id;
        }
        foreach (EventAccessTool::query()->whereIn('event_id', array_keys($tools))->orderBy('id')->get()->all() as $row) {
            $tools[$row->event_id][$row->tool_id] = $row->instructor_first;
        }
        $access = [];
        foreach ($events as $event) {
            $access[$event->id] = new EventAccess($areas[$event->id], $tools[$event->id], $event->access_starts_before_seconds, $event->access_ends_after_seconds, $event->instructor_first_at_outside_doors);
        }

        return $access;
    }

    /**
     * Publish an event. One published already is answered as it stands, and nothing is announced again.
     *
     * @param  Event  $event  The event; it is given the stored values after the change.
     * @return Event|Refusal A refusal: `eventCanceled`; `privateNotPublished` for a private event;
     *                       `eventEnded` for an event whose every meeting has ended; `eventIncomplete`
     *                       naming each thing missing: a meeting, a place, and where a person registers
     *                       here, a member's price and, unless it is for members, a nonmember's.
     */
    public function publish(Event $event): Event|Refusal
    {
        return $this->database->transaction(function () use ($event): Event|Refusal {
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
                $missing = [];
                if ($meetings === []) {
                    $missing['meetings'] = 'It needs a meeting.';
                }
                if ($locked->place_type === null) {
                    $missing['place'] = 'It needs a place.';
                }
                if ($locked->registration === EventRegistration::Here && $locked->memberPrice() === null) {
                    $missing['prices.member'] = 'People register here, so it needs a member\'s price, zero where it is free.';
                }
                if ($locked->registration === EventRegistration::Here && $this->rules->one($locked)->whoCanCome->audience === EventAudience::Everyone && $locked->nonmemberPrice() === null) {
                    $missing['prices.nonmember'] = 'It is for everyone and people register here, so it needs a nonmember\'s price, zero where it is free.';
                }
                if ($missing !== []) {
                    return new Refusal(RefusalCode::EventIncomplete, 'This event lacks what publishing it needs.', 'The event lacks '.implode(', ', array_keys($missing)).'.', $missing);
                }
                $locked->published_at = CarbonImmutable::instance($this->days->now());
                $locked->save();
                $this->hooks->announce(HookName::EventPublished, ['eventId' => $locked->public_id]);
            }
            $event->setRawAttributes($locked->getAttributes(), true);

            return $event;
        });
    }

    /**
     * Cancel an event, with a reason: it frees its room, and a published one stays on the calendar,
     * marked, until it is over. One canceled already is answered as it stands.
     *
     * @param  Event  $event  The event; it is given the stored values after the change.
     * @param  string  $reason  Why, as people will read it.
     * @return Event|Refusal A refusal with code `eventEnded` for an event that is over.
     */
    public function cancel(Event $event, string $reason): Event|Refusal
    {
        return $this->database->transaction(function () use ($event, $reason): Event|Refusal {
            $locked = self::lock($event);
            if ($locked->canceled_at === null) {
                if ($this->isOver($this->meetingsOf([$locked])[$locked->id] ?? [])) {
                    return self::ended();
                }
                $published = $locked->state() === EventState::Published;
                $locked->canceled_at = CarbonImmutable::instance($this->days->now());
                $locked->cancel_reason = $reason;
                $locked->save();
                if ($published) {
                    $this->hooks->announce(HookName::EventCanceled, ['eventId' => $locked->public_id]);
                }
            }
            $event->setRawAttributes($locked->getAttributes(), true);

            return $event;
        });
    }

    /**
     * Write an event whose facts, place and times were checked, in the open transaction: for a repeat and
     * for a new event. A published one is announced.
     *
     * @param  EventFacts  $facts  Its facts, settled.
     * @param  ?EventPlace  $place  Its place; null for none.
     * @param  list<MeetingSpan>  $spans  Its meetings.
     * @param  ?int  $firstOfRun  The row key of the first event of its run, for a repeat.
     * @param  bool  $published  Whether it is published as it is made.
     * @param  EventAccess  $access  What its registrations open, its places found.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function make(EventFacts $facts, ?EventPlace $place, array $spans, ?int $firstOfRun, bool $published, EventAccess $access): Event
    {
        if ($this->database->transactionLevel() === 0) {
            throw new \LogicException('An event is made inside a transaction.');
        }
        $event = new Event(['first_of_run_event_id' => $firstOfRun, 'published_at' => $published ? CarbonImmutable::instance($this->days->now()) : null]);
        $this->writeFacts($event, $facts);
        self::writePlace($event, $place);
        self::writeAccess($event, $access);
        $event->save();
        $this->writeTies($event, $facts);
        $this->writeAccessPlaces($event, $access);
        foreach ($spans as $span) {
            (new EventMeeting(['event_id' => $event->id, 'starts_at' => CarbonImmutable::instance($span->start), 'ends_at' => CarbonImmutable::instance($span->end)]))->save();
        }
        if ($published) {
            $this->hooks->announce(HookName::EventPublished, ['eventId' => $event->public_id]);
        }

        return $event;
    }

    /**
     * Whether some spans would clash in a room with what its events hold, checked under the room's lock,
     * which is held to the end of the transaction so the save that follows is seen by the next check.
     *
     * @param  int  $roomKey  The room's row key.
     * @param  list<MeetingSpan>  $wanted  The spans wanted, each with its holder.
     * @param  ?int  $except  The row key of an event whose own meetings are not counted; null for none.
     * @param  string  $field  The field the refusal names.
     * @return ?Refusal A refusal with code `roomClash` naming the other event and its time; null for none.
     *
     * @throws \RuntimeException When another save of the room did not finish in time.
     */
    public function roomClash(int $roomKey, array $wanted, ?int $except, string $field): ?Refusal
    {
        if ($wanted === []) {
            return null;
        }
        if (! $this->locks->takeForTransaction(self::ROOM_LOCK.$roomKey, self::ROOM_LOCK_WAIT_SECONDS, $this->database)) {
            throw new \RuntimeException('Another save of the room did not finish in time.');
        }
        $from = min(array_map(static fn (MeetingSpan $span): \DateTimeImmutable => $span->start, $wanted));
        $until = max(array_map(static fn (MeetingSpan $span): \DateTimeImmutable => $span->end, $wanted));
        $query = EventMeeting::query()
            ->join('events', 'events.id', '=', 'event_meetings.event_id')
            ->where('events.place_type', EventPlaceType::Room->value)
            ->where('events.room_id', $roomKey)
            ->whereNull('events.canceled_at')
            ->where('event_meetings.starts_at', '<', CarbonImmutable::instance($until)->format('Y-m-d H:i:s.uP'))
            ->where('event_meetings.ends_at', '>', CarbonImmutable::instance($from)->format('Y-m-d H:i:s.uP'))
            ->select(['event_meetings.*']);
        if ($except !== null) {
            $query->where('events.id', '<>', $except);
        }
        $held = [];
        foreach ($query->get() as $meeting) {
            $held[] = new MeetingSpan($meeting->starts_at->toDateTimeImmutable(), $meeting->ends_at->toDateTimeImmutable(), $meeting->event_id);
        }
        $clash = Spans::firstClash($wanted, $held);
        if ($clash === null) {
            return null;
        }
        [, $other] = $clash;
        $holders = $this->byKeys([$other->holder]);
        $titles = [];
        foreach ($this->rules->of($holders) as $key => $rules) {
            $titles[$key] = $rules->title;
        }
        $room = $this->rooms->byKeys([$roomKey])[$roomKey] ?? null;
        $what = isset($titles[$other->holder]) ? $titles[$other->holder] : 'another of these meetings';
        $words = ($room === null ? 'That room' : $room->name).' is held then by '.$what.', from '.$this->shown($other->start).' to '.$this->shown($other->end).'.';

        return new Refusal(RefusalCode::RoomClash, $words, 'A meeting overlaps a meeting the room is held for: '.$words, [$field => $words]);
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
     * The meetings of some events, each event's first first.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, list<EventMeeting>> By the events' row keys; an event with none is left out.
     */
    public function meetingsOf(array $events): array
    {
        $meetings = [];
        if ($events === []) {
            return $meetings;
        }
        foreach (EventMeeting::query()->whereIn('event_id', array_map(static fn (Event $event): int => $event->id, $events))->orderBy('starts_at')->orderBy('id')->get() as $meeting) {
            $meetings[$meeting->event_id][] = $meeting;
        }

        return $meetings;
    }

    /**
     * An event's own facts as they stand: a general event's title, text, categories, who can come and the
     * waiver among them, and none of those for a class.
     *
     * @param  Event  $event  The event.
     */
    public function factsOf(Event $event): EventFacts
    {
        $general = $event->course_id === null;
        $rules = $general ? $this->rules->one($event) : null;

        return new EventFacts(
            $event->title,
            $event->description,
            $rules->categoryKeys ?? [],
            $event->course_id,
            $rules?->whoCanCome,
            $event->waiver_asked,
            $event->private,
            $event->note,
            $event->registration,
            $event->seat_limit,
            $event->memberPrice(),
            $event->nonmemberPrice(),
            $event->materialsFee(),
            $event->length_seconds,
            $event->cancel_hours_before,
            $event->refund_percent_after,
            $event->registration_closes_at?->toDateTimeImmutable(),
            $event->guest_limit,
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
     * Who an event is for: a general event's own, a class's course's.
     *
     * @param  Event  $event  The event.
     */
    public function audienceOf(Event $event): EventAudience
    {
        return $this->rules->one($event)->whoCanCome->audience;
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
        return $event->place_type === null ? null : new EventPlace($event->place_type, $event->room_id, $event->online_link, $event->place_words);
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
     * everyone with every band alone, registered for here, asking the waiver, not private, on the settings'
     * terms, closing when it starts.
     */
    private function blank(): EventFacts
    {
        return new EventFacts(null, '', [], null, new WhoCanCome(EventAudience::Everyone, new AgeLines([])), true, false, null, EventRegistration::Here, null, null, null, null, null,
            $this->settings->integer(EventTermsSettings::CANCEL_HOURS_BEFORE), $this->settings->integer(EventTermsSettings::REFUND_AFTER_DEADLINE), null);
    }

    /**
     * The facts a new event started from a previous one takes (R412): everything of the previous event's
     * own but its note, which is for that one event. A class's rules are its course's, so they are not among
     * them.
     *
     * @param  Event  $from  The previous event.
     */
    private function startedFrom(Event $from): EventFacts
    {
        $facts = $this->factsOf($from);

        return new EventFacts($facts->title, $facts->description, $facts->categoryKeys, $facts->courseKey, $facts->whoCanCome, $facts->waiverAsked, $facts->private, null, $facts->registration, $facts->seats, $facts->memberPrice, $facts->nonmemberPrice, $facts->materialsFee, $facts->lengthSeconds, $facts->cancelHoursBefore, $facts->refundPercentAfter, $facts->registrationClosesAt, $facts->guestLimit);
    }

    /**
     * The facts of a class of a course (R392): the course named, and, where the event is not started from a
     * previous one, the course's usual arrangements, its prices, its materials fee, its length and its
     * seats, which are then the class's own. Nothing of the course's rules is taken.
     *
     * @param  EventFacts  $base  The facts so far.
     * @param  CourseFacts  $course  The course.
     * @param  bool  $arrangements  Whether the course's usual arrangements fill the facts.
     */
    private static function fromCourse(EventFacts $base, CourseFacts $course, bool $arrangements): EventFacts
    {
        return $arrangements
            ? new EventFacts(null, null, [], $course->key, null, null, $base->private, $base->note, $base->registration, $course->seats, $course->memberPrice, $course->nonmemberPrice, $course->materialsFee, $course->lengthSeconds, $base->cancelHoursBefore, $base->refundPercentAfter, $base->registrationClosesAt, $base->guestLimit)
            : new EventFacts(null, null, [], $course->key, null, null, $base->private, $base->note, $base->registration, $base->seats, $base->memberPrice, $base->nonmemberPrice, $base->materialsFee, $base->lengthSeconds, $base->cancelHoursBefore, $base->refundPercentAfter, $base->registrationClosesAt, $base->guestLimit);
    }

    /**
     * The facts after what was sent, checked and settled.
     *
     * @param  EventFacts  $base  The facts before.
     * @param  EventInput  $input  What was sent.
     * @param  ?EventFacts  $current  The event's facts as they stand, for a change: a retired category or
     *                                course it names already is kept; null for a new event.
     * @param  ?Event  $event  The event changed, for whether its course may change; null for a new event.
     * @return EventFacts|Refusal The refusals of {@see create()} and {@see change()} for its facts.
     */
    private function applied(EventFacts $base, EventInput $input, ?EventFacts $current, ?Event $event = null): EventFacts|Refusal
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
        if ($courseKey !== null) {
            $course ??= $this->courses->byKeys([$courseKey])[$courseKey] ?? null;
            if ($course === null) {
                return self::unknown('courseId', 'No course in use has that id.');
            }
            $sent = $input->courseFactsSent();
            if ($sent !== []) {
                $words = 'This is set on the course, and every class of it follows it. Change it on the course.';

                return new Refusal(RefusalCode::SetOnTheCourse, 'What a class is and who can attend are set on its course. Change them on the course.', 'A class is sent none of its course\'s facts: '.implode(', ', $sent).'.', array_fill_keys($sent, $words));
            }
        }
        $general = $courseKey === null;
        $wasClass = $base->courseKey !== null;
        $from = $general && $wasClass ? ($this->courses->byKeys([$base->courseKey])[$base->courseKey] ?? null) : null;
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
            foreach ($input->categoryIds ?? [] as $id) {
                $category = $this->categories->find($id);
                if ($category === null || ($category->retired && ! in_array($category->key, $current->categoryKeys ?? [], true))) {
                    return self::unknown('categoryIds', 'No category in use has the id '.$id.'.');
                }
                $categoryKeys[] = $category->key;
            }
        }
        $categoryKeys = array_values(array_unique($categoryKeys));
        if ($general) {
            if ($title === null || trim($title) === '') {
                return StandardRefusals::malformed(['title' => 'A general event has a title.']);
            }
            if ($categoryKeys === [] || count($categoryKeys) > self::MOST_CATEGORIES) {
                return StandardRefusals::malformed(['categoryIds' => 'A general event names one to '.self::MOST_CATEGORIES.' categories.']);
            }
        }
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        $prices = [];
        foreach (['member' => $base->memberPrice, 'nonmember' => $base->nonmemberPrice, 'materialsFee' => $base->materialsFee] as $name => $price) {
            $field = 'prices.'.$name;
            if ($input->has($field)) {
                $price = match ($name) {
                    'member' => $input->memberPrice,
                    'nonmember' => $input->nonmemberPrice,
                    default => $input->materialsFee,
                };
                if ($price !== null && $price->currency !== $currency) {
                    return new Refusal(RefusalCode::CurrencyRefused, "Prices here are in {$currency}.", "{$field} is in {$price->currency}; the organization charges in {$currency}.", [$field => "Prices here are in {$currency}."]);
                }
            }
            $prices[$name] = $price;
        }
        $whoCanCome ??= new WhoCanCome(EventAudience::Everyone, new AgeLines([]));
        $audience = $course === null ? $whoCanCome->audience : $course->whoCanCome->audience;

        $settled = (new EventFacts(
            $title,
            $description ?? '',
            $categoryKeys,
            $courseKey,
            $whoCanCome,
            $input->has('waiverAsked') && $input->waiverAsked !== null ? $input->waiverAsked : ($from === null ? ($base->waiverAsked ?? true) : $from->waiverAsked),
            $input->has('private') && $input->private !== null ? $input->private : $base->private,
            $input->has('note') ? ($input->note === null || trim($input->note) === '' ? null : $input->note) : $base->note,
            $input->has('registration') && $input->registration !== null ? $input->registration : $base->registration,
            $input->has('seats') ? $input->seats : $base->seats,
            $prices['member'],
            $prices['nonmember'],
            $prices['materialsFee'],
            $base->lengthSeconds,
            $input->has('cancelHoursBefore') && $input->cancelHoursBefore !== null ? $input->cancelHoursBefore : $base->cancelHoursBefore,
            $input->has('refundPercentAfter') && $input->refundPercentAfter !== null ? $input->refundPercentAfter : $base->refundPercentAfter,
            $input->has('registrationClosesAt') ? $input->registrationClosesAt : $base->registrationClosesAt,
            $input->has('guestLimit') && $input->guestLimit !== null ? $input->guestLimit : $base->guestLimit,
        ))->settled($currency, $audience);
        if ($settled->guestLimit > 0) {
            $inTheWay = GuestRule::inTheWay(
                $settled->registration,
                ['prices.member' => $settled->memberPrice, 'prices.nonmember' => $settled->nonmemberPrice, 'prices.materialsFee' => $settled->materialsFee],
                $course === null ? ($settled->waiverAsked ?? true) : $course->waiverAsked,
                ($course === null ? $whoCanCome : $course->whoCanCome)->ageLines,
            );
            if ($inTheWay !== []) {
                return new Refusal(RefusalCode::GuestsNotAllowed, 'Guests come only to an event registered for here, with nothing to pay, no waiver, and open to every age alone.', 'The event as it would stand takes no guests: '.implode(', ', array_keys($inTheWay)).'.', ['guestLimit' => 'Set it to 0, or change what stands in the way.', ...$inTheWay]);
            }
        }

        return $settled;
    }

    /**
     * Why facts copied from a previous event cannot be a new event's: a category or a course retired since.
     *
     * @param  EventFacts  $facts  The facts.
     */
    private function refusalOfRetired(EventFacts $facts): ?Refusal
    {
        foreach ($this->categories->byKeys($facts->categoryKeys) as $category) {
            if ($category->retired) {
                return self::unknown('categoryIds', 'The previous event names a deleted category: send categoryIds.');
            }
        }
        if ($facts->courseKey !== null && ($this->courses->byKeys([$facts->courseKey])[$facts->courseKey] ?? null)?->retired !== false) {
            return self::unknown('courseId', 'The previous event\'s course is deleted: send courseId.');
        }

        return null;
    }

    /**
     * A place as sent, resolved.
     *
     * @param  EventPlaceInput  $place  The place.
     * @param  ?int  $currentRoomKey  The room the event holds already, which may be retired since; null for none.
     * @return EventPlace|Refusal A refusal with code `unknownReference` naming `place.roomId` for a room
     *                            not on record, or retired and not the event's.
     */
    private function placeOf(EventPlaceInput $place, ?int $currentRoomKey): EventPlace|Refusal
    {
        if ($place->type !== EventPlaceType::Room) {
            return new EventPlace($place->type, null, $place->type === EventPlaceType::Online ? $place->onlineLink : null, $place->type === EventPlaceType::Elsewhere ? $place->words : null);
        }
        $room = $place->roomId === null ? null : $this->rooms->find($place->roomId);
        if ($room === null || ($room->retired && $room->key !== $currentRoomKey)) {
            return self::unknown('place.roomId', 'No room in use has that id.');
        }

        return new EventPlace(EventPlaceType::Room, $room->key);
    }

    /**
     * Meetings as sent, each with its end, in order of their starts, with the index each was sent at.
     *
     * @param  list<MeetingInput>  $meetings  The meetings.
     * @param  ?int  $lengthSeconds  The event's length, for a meeting sent with no end.
     * @return list<array{0: MeetingInput, 1: MeetingSpan}>|Refusal A refusal with code `malformed` naming
     *                                                              a meeting with no end and no length to
     *                                                              take it from, or `meetings` for two that
     *                                                              overlap.
     */
    private function spansOf(array $meetings, ?int $lengthSeconds): array|Refusal
    {
        $spans = [];
        foreach ($meetings as $index => $meeting) {
            $end = $meeting->endsAt;
            if ($end === null) {
                if ($lengthSeconds === null) {
                    return StandardRefusals::malformed(["meetings.{$index}.endsAt" => 'Give its end: the event has no length to take it from.']);
                }
                $end = $meeting->startsAt->modify("+{$lengthSeconds} seconds");
            }
            if ($end <= $meeting->startsAt) {
                return StandardRefusals::malformed(["meetings.{$index}.endsAt" => 'A meeting ends after it starts.']);
            }
            $spans[] = [$meeting, new MeetingSpan($meeting->startsAt, $end)];
        }
        usort($spans, static fn (array $a, array $b): int => $a[1]->start <=> $b[1]->start);
        for ($index = 1; $index < count($spans); $index++) {
            if ($spans[$index - 1][1]->overlaps($spans[$index][1])) {
                return StandardRefusals::malformed(['meetings' => 'Two meetings of one event overlap.']);
            }
        }

        return $spans;
    }

    /**
     * Write an event's meetings: one sent with an id moves that one, one with none is new, one not sent is
     * removed.
     *
     * @param  Event  $event  The event, locked.
     * @param  list<array{0: MeetingInput, 1: MeetingSpan}>  $spans  The meetings sent, with their ends.
     * @param  array<string, EventMeeting>  $existing  The meetings it has, by public id.
     * @return bool Whether any meeting changed.
     */
    private function writeMeetings(Event $event, array $spans, array $existing): bool
    {
        $changed = false;
        $kept = [];
        foreach ($spans as [$input, $span]) {
            $meeting = $input->id === null ? new EventMeeting(['event_id' => $event->id]) : $existing[$input->id];
            $kept[] = $input->id;
            $start = CarbonImmutable::instance($span->start);
            $end = CarbonImmutable::instance($span->end);
            if ($meeting->exists && $meeting->starts_at->equalTo($start) && $meeting->ends_at->equalTo($end)) {
                continue;
            }
            $meeting->starts_at = $start;
            $meeting->ends_at = $end;
            $meeting->save();
            $changed = true;
        }
        foreach ($existing as $id => $meeting) {
            if (! in_array($id, $kept, true)) {
                $meeting->delete();
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * Put an event's facts on its record, unsaved.
     *
     * @param  Event  $event  The event.
     * @param  EventFacts  $facts  Its facts, settled.
     */
    private function writeFacts(Event $event, EventFacts $facts): void
    {
        $event->fill([
            'title' => $facts->title,
            'description' => $facts->description,
            'course_id' => $facts->courseKey,
            'audience' => $facts->whoCanCome?->audience,
            'private' => $facts->private,
            'note' => $facts->note,
            'registration' => $facts->registration,
            'seat_limit' => $facts->seats,
            'member_price_amount' => $facts->memberPrice?->amount,
            'member_price_currency' => $facts->memberPrice?->currency,
            'nonmember_price_amount' => $facts->nonmemberPrice?->amount,
            'nonmember_price_currency' => $facts->nonmemberPrice?->currency,
            'materials_fee_amount' => $facts->materialsFee?->amount,
            'materials_fee_currency' => $facts->materialsFee?->currency,
            'length_seconds' => $facts->lengthSeconds,
            'waiver_asked' => $facts->waiverAsked,
            'cancel_hours_before' => $facts->cancelHoursBefore,
            'refund_percent_after' => $facts->refundPercentAfter,
            'registration_closes_at' => $facts->registrationClosesAt === null ? null : CarbonImmutable::instance($facts->registrationClosesAt),
            'guest_limit' => $facts->guestLimit,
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
        $event->fill(['place_type' => $place?->type, 'room_id' => $place?->roomKey, 'online_link' => $place?->onlineLink, 'place_words' => $place?->words]);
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
     * Write the places an event's registrations open, whole: each named given a row, a tool's row given
     * whether it waits, and each other's row removed. A row that does not change is not written.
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
        }
        foreach ($access->areaKeys as $key) {
            if (! in_array($key, $hadAreas, true)) {
                (new EventAccessArea(['event_id' => $event->id, 'area_id' => $key]))->save();
            }
        }
        $tools = $access->tools;
        foreach (EventAccessTool::query()->where('event_id', $event->id)->get()->all() as $row) {
            if (! array_key_exists($row->tool_id, $tools)) {
                $row->delete();

                continue;
            }
            $row->instructor_first = $tools[$row->tool_id];
            if ($row->isDirty()) {
                $row->save();
            }
            unset($tools[$row->tool_id]);
        }
        foreach ($tools as $key => $instructorFirst) {
            (new EventAccessTool(['event_id' => $event->id, 'tool_id' => $key, 'instructor_first' => $instructorFirst]))->save();
        }
    }

    /**
     * Write a general event's categories and age lines as its facts name them, adding and removing rows: a
     * class has none of its own, so every row it had is removed.
     *
     * @param  Event  $event  The event, saved.
     * @param  EventFacts  $facts  Its facts.
     */
    private function writeTies(Event $event, EventFacts $facts): void
    {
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
     * @param  EventFacts  $before  The facts before.
     * @param  EventFacts  $after  The facts after.
     * @return list<string>
     */
    private static function changedFields(EventFacts $before, EventFacts $after): array
    {
        $sameMoney = static fn (?Money $a, ?Money $b): bool => $a?->amount === $b?->amount && $a?->currency === $b?->currency;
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
            'prices' => ! $sameMoney($before->memberPrice, $after->memberPrice) || ! $sameMoney($before->nonmemberPrice, $after->nonmemberPrice) || ! $sameMoney($before->materialsFee, $after->materialsFee),
            'waiverAsked' => $before->waiverAsked !== $after->waiverAsked,
            'terms' => $before->cancelHoursBefore !== $after->cancelHoursBefore || $before->refundPercentAfter !== $after->refundPercentAfter,
            'registrationClosesAt' => $before->registrationClosesAt?->getTimestamp() !== $after->registrationClosesAt?->getTimestamp(),
            'guestLimit' => $before->guestLimit !== $after->guestLimit,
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
