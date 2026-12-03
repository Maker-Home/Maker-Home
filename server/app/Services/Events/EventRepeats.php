<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\EventGround\AreaBook;
use App\Contracts\EventGround\CourseBook;
use App\Contracts\EventGround\EventCategoryBook;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\EventState;
use App\Enums\Events\RecurrenceFrequency;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Services\Items\ListedItems;
use App\Support\Api\StandardRefusals;
use App\Support\EventGround\EventAccess;
use App\Support\Events\EventFacts;
use App\Support\Events\EventPictureCopy;
use App\Support\Events\EventPictureRefused;
use App\Support\Events\EventPlace;
use App\Support\Events\EventsSettings;
use App\Support\Events\MeetingArea;
use App\Support\Events\MeetingSpan;
use App\Support\Events\PlannedMeeting;
use App\Support\Events\Recurrence;
use App\Support\Events\RecurrenceRule;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Repeating an event by a recurrence, the calendar standard's rule, as one act (docs/design.md EVT-15): one
 * event for each date the rule gives after the event's first meeting, through its end, at most 366, each an
 * event of its own in the state of the one repeated, each naming the first event of its run, with every
 * meeting moved by whole days on the organization's calendar and kept at its time of day there, across a
 * change of the clocks. No seconds are added. The rule's dates are {@see RecurrenceRule}'s to give.
 *
 * The rule is kept on the run's first event, as the standard's text from the first meeting of the event
 * repeated. An event in no run becomes the first of its run. The last event of a run that is not canceled
 * may be repeated: its repeats join that run, and the run's rule is replaced by the new one, while the
 * events already made keep their dates. An event of a run with a later event that is not canceled is not
 * repeated: a run is changed from its end, as the usual calendars change a series. The run's first event,
 * where the rule is written, is locked first, then the event repeated, then the area; the event's meetings,
 * place and cancel are read again under those locks, so a repeat that waited on a move follows the times
 * moved, and one that waited on a cancel is refused.
 *
 * Every repeat's meetings hold the event's area, and one clash, with another event or among the repeats,
 * makes none of them, unless the caller says to save the double booking anyway. Each repeat is taught by
 * those who teach the event, of a class those still on its course's list of instructors, so a published
 * class repeats only while one of them is left: a class is never published with nobody teaching it (EVT-18).
 * Each repeat of a general event begins with a copy of the event's picture, its own, read once and kept
 * under each repeat in the act that makes them (EVT-38); a class's picture is its course's, so its repeats
 * copy none. A repeat of a general event is given copies of its pricing levels, each carrying the tax
 * classes its seat and its materials fee are set apart in, with their advice (EVT-43, PAY-67); a class's are its course's. Each repeat lists
 * the links the event it copies lists (EVT-11), so a run's links stay within it.
 *
 * A recurrence that never ends keeps its events made a number of days ahead of today where the
 * organization is, a setting ({@see EventsSettings::RECURRENCE_DAYS_AHEAD}): a repeat makes those within
 * it, and each day {@see makeAhead()} makes the next, each a copy of the run's last event that is not
 * canceled, as a repeat makes them, and none where a repeat would be refused. Such a run is not repeated
 * again: a cancel of this and following events ends its rule first. {@see makeAhead()} locks the run's first
 * event and then the area alone, and reads the event it copies under the first event's lock, which every
 * write of an event of a run takes before the event's own.
 */
final readonly class EventRepeats
{
    /** The most events one repeat makes, a year of days. */
    public const int MOST_EVENTS = RecurrenceRule::MOST_EVENTS;

    /** How a moment is written into a query, with its microseconds and its offset. */
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    /** What a person reads where a run that never ends is repeated again. */
    private const string NEVER_ENDS = 'This run repeats with no end. Cancel this and following events to end it first.';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction the repeats are made in. Its default connection is asked at each call.
     * @param  EventBook  $book  The events.
     * @param  EventDays  $days  The organization's calendar.
     * @param  AreaBook  $areas  Whether the area is retired.
     * @param  EventCategoryBook  $categories  Whether a category is retired.
     * @param  CourseBook  $courses  Whether the course is retired.
     * @param  EventInstructors  $instructors  Who teaches the event, named on each repeat.
     * @param  EventPictures  $pictures  The event's picture, copied to each repeat.
     * @param  EventLinks  $links  The links the event lists, carried to each repeat.
     * @param  SettingsReader  $settings  How many days ahead a recurrence that never ends keeps its events made.
     * @param  ListedItems  $items  The Store items a general event lists, carried to each repeat.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private EventBook $book,
        private EventDays $days,
        private AreaBook $areas,
        private EventCategoryBook $categories,
        private CourseBook $courses,
        private EventInstructors $instructors,
        private EventPictures $pictures,
        private EventLinks $links,
        private SettingsReader $settings,
        private ListedItems $items,
    ) {}

    /**
     * Repeat an event by a recurrence, in the parts the request gives.
     *
     * @param  Event  $event  The event repeated.
     * @param  RecurrenceFrequency  $frequency  How often.
     * @param  int  $interval  Every so many of them, from 1 to 99.
     * @param  list<string>  $byDay  The weekdays of a weekly repeat, which left empty is the first meeting's; or the one numbered weekday of a monthly one; empty for none.
     * @param  list<int>  $byMonthDay  The one day of the month of a monthly repeat; empty for none.
     * @param  ?int  $count  How many events it holds, the event repeated among them; null where it ends on a day or never.
     * @param  ?string  $until  The day it ends, `Y-m-d` where the organization is; null where it ends by a count or never.
     * @param  bool  $allowDoubleBooking  Whether repeats at a time the area is held are made all the same.
     * @return list<Event>|Refusal The events made, in order; a refusal: `eventCanceled`; `eventIncomplete`
     *                             naming `meetings` for an event with no meeting to repeat, or
     *                             `instructors` for a published class whose repeats nobody would teach;
     *                             `unknownReference` for an area, a category or a course retired since;
     *                             `malformed` naming the field of `recurrence` a rule the organization does
     *                             not offer from the first meeting fails, more than 366 events among them,
     *                             or `recurrence` for an event of a run with a later event that is not
     *                             canceled or of a run whose rule never ends; `areaClash` naming
     *                             `recurrence`, unless a double booking is
     *                             allowed; `unavailable` where the event's picture cannot be read or kept
     *                             again now.
     */
    public function repeat(Event $event, RecurrenceFrequency $frequency, int $interval, array $byDay, array $byMonthDay, ?int $count, ?string $until, bool $allowDoubleBooking = false): array|Refusal
    {
        if ($event->canceled_at !== null) {
            return EventBook::canceled();
        }
        $meetings = $this->book->meetingsOf([$event])[$event->id] ?? [];
        $facts = $this->book->factsOf($event);
        $retired = $this->retired($facts, $this->book->meetingAreasOf([$event]));
        if ($retired !== null) {
            return $retired;
        }
        $through = $this->aheadThrough();
        // Asked here so that a rule refused copies no picture; worked out again under the locks below.
        $planned = $this->planned($meetings, $this->book->meetingAreasOf([$event]), $facts, $frequency, $interval, $byDay, $byMonthDay, $count, $until, $through);
        if ($planned instanceof Refusal) {
            return $planned;
        }
        $firstOfRun = $event->first_of_run_event_id ?? $event->id;
        $published = $event->state() === EventState::Published;
        $access = $this->book->accessOf([$event])[$event->id];
        $picture = $this->pictures->copyOf($event);
        if ($picture instanceof Refusal) {
            return $picture;
        }

        try {
            return $this->connections->connection()->transaction(function () use ($event, $facts, $frequency, $interval, $byDay, $byMonthDay, $count, $until, $through, $firstOfRun, $published, $access, $allowDoubleBooking, $picture): array|Refusal {
                // Read under the locks, so a change to who teaches it lands before or after the repeats,
                // and a second repeat of it waits and then finds this one's events after it.
                // The run's first event before the event repeated, the order every write that takes two events
                // of one run takes them in.
                $first = Event::query()->whereKey($firstOfRun)->lockForUpdate()->firstOrFail();
                $locked = $firstOfRun === $event->id ? $first : Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
                // A cancel this repeat waited on, of the event alone or of a range of its run, has ended it.
                if ($locked->canceled_at !== null) {
                    return EventBook::canceled();
                }
                if ($first->recurrence !== null && self::neverEnds(RecurrenceRule::fromText($first->recurrence))) {
                    return StandardRefusals::malformed(['recurrence' => self::NEVER_ENDS]);
                }
                // The event's times and place as they stand under the locks: a move that this repeat waited on
                // has moved them since they were first read.
                $meetings = $this->book->meetingsOf([$locked])[$locked->id] ?? [];
                $planned = $this->planned($meetings, $this->book->meetingAreasOf([$locked]), $facts, $frequency, $interval, $byDay, $byMonthDay, $count, $until, $through);
                if ($planned instanceof Refusal) {
                    return $planned;
                }
                [$rule, $repeats, $closings] = $planned;
                $place = EventBook::storedPlace($locked);
                if ($this->hasLaterInRun($firstOfRun, $locked->id, $meetings[0]->starts_at)) {
                    return StandardRefusals::malformed(['recurrence' => 'This event has later events in its run. Repeat the last of them.']);
                }
                $made = $this->made($locked, $firstOfRun, $facts, $place, $repeats, $closings, $published, $access, $picture, $allowDoubleBooking);
                if ($made instanceof Refusal) {
                    return $made;
                }
                // The run's rule, from the first meeting of the event repeated, in place of any it had.
                $first->recurrence = $rule;
                $first->save();

                return $made;
            });
        } catch (EventPictureRefused $refused) {
            return $refused->refusal instanceof Refusal ? $refused->refusal : $refused->refusal->refusal();
        }
    }

    /**
     * The last day a recurrence that never ends keeps its events made through: today where the organization
     * is, and the setting's days after it.
     *
     * @return string The day, `Y-m-d` where the organization is.
     */
    public function aheadThrough(): string
    {
        $today = new \DateTimeImmutable($this->days->dayOf($this->days->now()), new \DateTimeZone('UTC'));

        return $today->add(new \DateInterval('P'.$this->settings->integer(EventsSettings::RECURRENCE_DAYS_AHEAD).'D'))->format('Y-m-d');
    }

    /**
     * The runs whose rule never ends and whose next event is due by a day, by the row key of each one's first
     * event, in two statements however many runs there are: one reads the rules that never end, and one, for
     * those runs together, each one's latest event by its first meeting, canceled ones among them, and its
     * last event that is not canceled. A run with no date due ({@see dueAfter()}) needs nothing, whatever its
     * events, and costs nothing more. A run with a date due and no event left that is not canceled, or no
     * meeting, is among them, since a repeat of it would be refused, and that is told. A kept rule that cannot
     * be read is among them too, so the failure is its run's alone.
     *
     * @param  string  $through  The last day made, `Y-m-d` where the organization is, as {@see aheadThrough()} gives it.
     * @return array<int, string> The public id of each run's first event, by its row key, in key order.
     */
    public function runsDue(string $through): array
    {
        $rules = [];
        $ids = [];
        $due = [];
        foreach ($this->connections->connection()->table('events')->whereNotNull('recurrence')->where('recurrence', 'not like', '%COUNT=%')->where('recurrence', 'not like', '%UNTIL=%')->orderBy('id')->get(['id', 'public_id', 'recurrence']) as $row) {
            $key = (int) $row->id;
            $ids[$key] = (string) $row->public_id;
            try {
                $rules[$key] = RecurrenceRule::fromText((string) $row->recurrence);
            } catch (\LogicException) {
                // Made again by makeAhead(), which throws for its run alone.
                $due[$key] = $ids[$key];
            }
        }
        if ($rules === []) {
            ksort($due);

            return $due;
        }
        $runs = $this->runsAsTheyStand(array_keys($rules));
        foreach ($rules as $key => $recurrence) {
            if (RecurrenceRule::daysBetween($recurrence, $this->dueAfter($recurrence, $runs[$key] ?? null), $through, 1) !== []) {
                $due[$key] = $ids[$key];
            }
        }
        ksort($due);

        return $due;
    }

    /**
     * Make the next events of a run whose rule never ends, through a day, in a transaction of its own: the
     * days its rule gives after the day {@see dueAfter()} gives, through the day, at most {@see MOST_EVENTS};
     * each a copy of the run's last event that is not canceled, its meetings moved by whole days, as a repeat
     * makes them, never a double booking. The run's first event is locked and its rule and its events read
     * again, so a rule a cancel has ended since, or replaced with one that ends, needs nothing; the event
     * copied is read under that lock alone, and then the area is locked. The copied event's picture is read
     * before the transaction, as a repeat reads it, and again under the lock only where another event is
     * copied by then. One refusal makes none.
     *
     * @param  int  $firstOfRun  The row key of the run's first event.
     * @param  string  $through  The last day made, `Y-m-d` where the organization is.
     * @return array{0: ?string, 1: list<Event>|Refusal} The day not made, `Y-m-d` there: the date that clashed
     *                                                   for a clash, else the first date due; null where none
     *                                                   was due or all were made; and the events made, in
     *                                                   order, or the refusal a repeat would give:
     *                                                   `eventCanceled` for a run with no event left that is
     *                                                   not canceled; `eventIncomplete` for a run with no
     *                                                   meeting or a published class nobody would teach;
     *                                                   `unknownReference` for an area, a category or a course
     *                                                   retired; `areaClash`; `unavailable` where the event's
     *                                                   picture cannot be read or kept now.
     *
     * @throws \LogicException For a kept rule that cannot be read.
     */
    public function makeAhead(int $firstOfRun, string $through): array
    {
        $read = $this->runsAsTheyStand([$firstOfRun])[$firstOfRun]['live'] ?? null;
        $copied = $read === null ? null : Event::query()->whereKey($read)->first();
        $picture = $copied === null ? null : $this->pictures->copyOf($copied);
        $day = null;
        try {
            return $this->connections->connection()->transaction(function () use ($firstOfRun, $through, $read, $picture, &$day): array {
                $first = Event::query()->whereKey($firstOfRun)->lockForUpdate()->firstOrFail();
                $recurrence = $first->recurrence === null ? null : RecurrenceRule::fromText($first->recurrence);
                if ($recurrence === null || ! self::neverEnds($recurrence)) {
                    return [null, []];
                }
                $run = $this->runsAsTheyStand([$firstOfRun])[$firstOfRun] ?? null;
                $dates = RecurrenceRule::daysBetween($recurrence, $this->dueAfter($recurrence, $run), $through, self::MOST_EVENTS);
                if ($dates === []) {
                    return [null, []];
                }
                $day = $dates[0];
                if ($run === null) {
                    return [$day, self::noMeeting()];
                }
                if ($run['live'] === null) {
                    return [$day, new Refusal(RefusalCode::EventCanceled, 'Every event of this run is canceled. Cancel this and following events to end it.', 'Every event of the run is canceled.')];
                }
                $source = $run['live'] === $first->id ? $first : Event::query()->whereKey($run['live'])->firstOrFail();
                $meetings = $this->book->meetingsOf([$source])[$source->id] ?? [];
                if ($meetings === []) {
                    return [$day, self::noMeeting()];
                }
                $facts = $this->book->factsOf($source);
                $place = EventBook::storedPlace($source);
                $retired = $this->retired($facts, $this->book->meetingAreasOf([$source]));
                if ($retired !== null) {
                    return [$day, $retired];
                }
                // Another event is copied than the one whose picture was read: a cancel came between.
                if ($run['live'] !== $read) {
                    $picture = $this->pictures->copyOf($source);
                }
                if ($picture instanceof Refusal) {
                    return [$day, $picture];
                }
                [$repeats, $closings] = $this->spans($meetings, $this->book->meetingAreasOf([$source]), $facts, self::shifts($this->days->local($meetings[0]->starts_at), $dates));
                $published = $source->state() === EventState::Published;
                $access = $this->book->accessOf([$source])[$source->id];
                $made = $this->made($source, $firstOfRun, $facts, $place, $repeats, $closings, $published, $access, $picture, false);
                if ($made instanceof Refusal && $made->code === RefusalCode::AreaClash) {
                    $day = $dates[$this->firstClashing($repeats)] ?? $day;
                }

                return [$made instanceof Refusal ? $day : null, $made];
            });
        } catch (EventPictureRefused $refused) {
            return [$day, $refused->refusal instanceof Refusal ? $refused->refusal : $refused->refusal->refusal()];
        }
    }

    /**
     * The day after which a run's dates are due. The job never skips a date nobody moved, and may make a date a
     * second time rather than skip one.
     *
     * It is the run's latest event's day, canceled events among them, and never before yesterday, so no date
     * already gone is made. Where the latest event was moved earlier off its date, it still stands for that
     * date: the rule's date nearest its day is later than its day, and the rule's date before that one is held
     * by another event of the run, which is on or after it. Then the count is from that nearest date, so the
     * date is not made again. A latest event moved earlier by more than half the interval cannot be told from
     * one moved later from the date before, so the count is from its own day, and the date it was moved off is
     * made again, to be canceled by hand. A latest event moved later stands for no date after its own day: a
     * date it was moved past, as a weekly event moved nine days on past the next week's date, is not made. A
     * run with no meeting counts from the rule's start.
     *
     * @param  Recurrence  $recurrence  The run's rule.
     * @param  ?array{latest: \DateTimeImmutable, beforeLatest: ?\DateTimeImmutable, live: ?int}  $run  The run as it stands; null for one with no meeting.
     * @return string The day, `Y-m-d` where the organization is.
     */
    private function dueAfter(Recurrence $recurrence, ?array $run): string
    {
        $latest = $run === null ? $recurrence->start->format('Y-m-d') : $this->days->dayOf($run['latest']);
        $yesterday = new \DateTimeImmutable($this->days->dayOf($this->days->now()), new \DateTimeZone('UTC'))->sub(new \DateInterval('P1D'))->format('Y-m-d');
        $after = $latest;
        $nearest = RecurrenceRule::nearestDay($recurrence, $latest);
        $before = $run === null || $run['beforeLatest'] === null ? null : $this->days->dayOf($run['beforeLatest']);
        if ($nearest !== null && $nearest > $latest && $before !== null) {
            $held = RecurrenceRule::dayBefore($recurrence, $nearest);
            if ($held !== null && $before >= $held) {
                $after = $nearest;
            }
        }

        return max($after, $yesterday);
    }

    /**
     * Of some repeats refused for a clash in their areas, the first that clashes on its own; the first where
     * none does alone, as where two of them clash with each other.
     *
     * @param  list<list<PlannedMeeting>>  $repeats  Each repeat's meetings, with their areas, locked already.
     * @return int The repeat's index.
     */
    private function firstClashing(array $repeats): int
    {
        foreach ($repeats as $index => $meetings) {
            if ($this->book->areaClashes(PlannedMeeting::wantedByArea($meetings), [], 'recurrence') !== null) {
                return $index;
            }
        }

        return 0;
    }

    /**
     * Make the repeats of an event, in the open transaction, under the run's locks: each taught by those who
     * teach the event, given its tax classes, its links, the Store items a general event lists and a copy of
     * its picture. Nothing is written where one is
     * refused.
     *
     * @param  Event  $source  The event copied, read under the locks.
     * @param  int  $firstOfRun  The row key of the run's first event.
     * @param  EventFacts  $facts  The event's facts.
     * @param  ?EventPlace  $place  The event's place.
     * @param  list<list<PlannedMeeting>>  $repeats  Each repeat's meetings, with their areas.
     * @param  list<?\DateTimeImmutable>  $closings  Each repeat's close of registration.
     * @param  bool  $published  Whether the event is published, and so is each repeat.
     * @param  EventAccess  $access  What the event's registrations open.
     * @param  ?EventPictureCopy  $picture  The event's picture, copied to each repeat; null for none.
     * @param  bool  $allowDoubleBooking  Whether repeats at a time the area is held are made all the same.
     * @return list<Event>|Refusal The events made, in order; a refusal: `eventIncomplete` naming `instructors`
     *                             for a published class whose repeats nobody would teach; `areaClash` naming
     *                             `recurrence`, unless a double booking is allowed.
     */
    private function made(Event $source, int $firstOfRun, EventFacts $facts, ?EventPlace $place, array $repeats, array $closings, bool $published, EventAccess $access, ?EventPictureCopy $picture, bool $allowDoubleBooking): array|Refusal
    {
        $teachers = $this->instructors->carriedToRepeats($source);
        if ($published && $source->course_id !== null && $teachers === []) {
            return new Refusal(RefusalCode::EventIncomplete, 'You can\'t repeat this class until it has an instructor.', 'The class is published and nobody would teach its repeats.', [EventBook::INSTRUCTORS => EventBook::NEEDS_INSTRUCTOR]);
        }
        $clash = $this->book->areaClashes(PlannedMeeting::wantedByArea(array_merge(...$repeats)), [], 'recurrence');
        if ($clash !== null && ! $allowDoubleBooking) {
            return $clash;
        }
        $made = [];
        foreach ($repeats as $index => $meetings) {
            // Registration closes as long before each repeat as it closes before the event repeated, and
            // each repeat's registrations open what the event's open (R412).
            $repeat = $this->book->make($facts->closingAt($closings[$index]), $place, $meetings, $firstOfRun, $published, $access);
            if ($picture !== null) {
                $this->pictures->giveCopy($repeat, $picture);
            }
            $made[] = $repeat;
        }
        $this->instructors->nameOnNew($made, $teachers);
        $this->links->carryToRepeats($source, $made);
        $this->items->copyTo($source, $made);

        return $made;
    }

    /**
     * The refusal of an event that names a category, a course or an area retired since; null for none.
     *
     * @param  EventFacts  $facts  The event's facts.
     * @param  array<int, list<MeetingArea>>  $areas  The areas its meetings name, by the meeting's row key.
     */
    private function retired(EventFacts $facts, array $areas): ?Refusal
    {
        foreach ($this->categories->byKeys($facts->categoryKeys) as $category) {
            if ($category->retired) {
                return EventBook::unknown('categoryIds', 'The event names a deleted category: change its categories first.');
            }
        }
        if ($facts->courseKey !== null && ($this->courses->byKeys([$facts->courseKey])[$facts->courseKey] ?? null)?->retired !== false) {
            return EventBook::unknown('courseId', 'The event\'s course is deleted.');
        }
        $keys = array_values(array_unique(array_map(static fn (MeetingArea $area): int => $area->areaKey, array_merge([], ...array_values($areas)))));
        foreach ($this->areas->byKeys($keys) as $area) {
            if ($area->retired) {
                return EventBook::unknown('meetings', 'An area the event is held in is retired: give its meetings another area first.');
            }
        }

        return null;
    }

    /**
     * Some runs as they stand, in one statement: each one's latest event by its first meeting, canceled ones
     * among them, the event before it, and its last event that is not canceled. A run none of whose events has
     * a meeting is left out.
     *
     * @param  list<int>  $runs  The row keys of the runs' first events.
     * @return array<int, array{latest: \DateTimeImmutable, beforeLatest: ?\DateTimeImmutable, live: ?int}> By the first event's row key: when the latest event's first meeting starts, when the one before it starts, null for none, and the row key of the last event that is not canceled, null for none.
     */
    private function runsAsTheyStand(array $runs): array
    {
        $connection = $this->connections->connection();
        $starts = $connection->table('events')
            ->join('event_meetings', 'event_meetings.event_id', '=', 'events.id')
            ->where(static function (QueryBuilder $run) use ($runs): void {
                $run->whereIn('events.id', $runs)->orWhereIn('events.first_of_run_event_id', $runs);
            })
            ->groupBy('events.id')
            ->selectRaw('coalesce(events.first_of_run_event_id, events.id) as run, events.id, events.canceled_at is null as live, min(event_meetings.starts_at) as starts');
        $found = [];
        foreach ($connection->table($starts, 'run_events')->groupBy('run')->selectRaw('run, max(starts) as latest, (array_agg(starts order by starts desc, id desc))[2] as before_latest, (array_agg(id order by starts desc, id desc) filter (where live))[1] as live_id')->get() as $row) {
            $found[(int) $row->run] = [
                'latest' => new \DateTimeImmutable((string) $row->latest),
                'beforeLatest' => $row->before_latest === null ? null : new \DateTimeImmutable((string) $row->before_latest),
                'live' => $row->live_id === null ? null : (int) $row->live_id,
            ];
        }

        return $found;
    }

    /**
     * Whether a recurrence never ends: it has neither a count nor an end day.
     *
     * @param  Recurrence  $recurrence  The recurrence.
     */
    private static function neverEnds(Recurrence $recurrence): bool
    {
        return $recurrence->count === null && $recurrence->until === null;
    }

    /**
     * The refusal of an event with no meeting to repeat.
     */
    private static function noMeeting(): Refusal
    {
        return new Refusal(RefusalCode::EventIncomplete, 'This event has no meeting to repeat.', 'The event has no meeting.', ['meetings' => 'It needs a meeting to repeat.']);
    }

    /**
     * The rule and each repeat's meetings and close of registration, from the event's meetings.
     *
     * @param  list<EventMeeting>  $meetings  The event's meetings, the first first.
     * @param  array<int, list<MeetingArea>>  $areas  The areas each meeting names, by the meeting's row key.
     * @param  EventFacts  $facts  The event's facts, its close of registration among them.
     * @param  RecurrenceFrequency  $frequency  How often.
     * @param  int  $interval  Every so many of them.
     * @param  list<string>  $byDay  The weekdays, which left empty for a weekly repeat is the first meeting's.
     * @param  list<int>  $byMonthDay  The day of the month.
     * @param  ?int  $count  How many events it holds.
     * @param  ?string  $until  The day it ends.
     * @param  string  $through  The last day made of a recurrence that never ends, `Y-m-d` where the organization is.
     * @return array{0: string, 1: list<list<PlannedMeeting>>, 2: list<?\DateTimeImmutable>}|Refusal The rule's text, each repeat's meetings and each one's close of registration; a refusal: `eventIncomplete` naming `meetings` for an event with none, or `malformed` as {@see RecurrenceRule::days()} gives it.
     */
    private function planned(array $meetings, array $areas, EventFacts $facts, RecurrenceFrequency $frequency, int $interval, array $byDay, array $byMonthDay, ?int $count, ?string $until, string $through): array|Refusal
    {
        if ($meetings === []) {
            return self::noMeeting();
        }
        $start = $this->days->local($meetings[0]->starts_at);
        if ($frequency === RecurrenceFrequency::Weekly && $byDay === []) {
            $byDay = [RecurrenceRule::WEEKDAYS[(int) $start->format('N') - 1]];
        }
        $recurrence = new Recurrence($frequency, $interval, $byDay, $byMonthDay, $count, $until, $start);
        $days = RecurrenceRule::days($recurrence, $through);
        if ($days instanceof Refusal) {
            return $days;
        }

        return [RecurrenceRule::text($recurrence), ...$this->spans($meetings, $areas, $facts, self::shifts($start, $days))];
    }

    /**
     * Each repeat's meetings and close of registration: the event's moved by whole days on the
     * organization's calendar, each meeting's areas copied with their parts moved alike.
     *
     * @param  list<EventMeeting>  $meetings  The event's meetings, the first first.
     * @param  array<int, list<MeetingArea>>  $areas  The areas each meeting names, by the meeting's row key.
     * @param  EventFacts  $facts  The event's facts, its close of registration among them.
     * @param  list<int>  $shifts  How many days each repeat lies after the event.
     * @return array{0: list<list<PlannedMeeting>>, 1: list<?\DateTimeImmutable>}
     */
    private function spans(array $meetings, array $areas, EventFacts $facts, array $shifts): array
    {
        $repeats = [];
        $closings = [];
        foreach ($shifts as $index => $shift) {
            $move = fn (\DateTimeInterface $moment): \DateTimeImmutable => $this->days->movedByDays($moment, $shift);
            $repeats[] = array_map(static fn (EventMeeting $meeting): PlannedMeeting => new PlannedMeeting(new MeetingSpan($meeting->starts_at->toDateTimeImmutable(), $meeting->ends_at->toDateTimeImmutable()), $areas[$meeting->id] ?? [])->moved($move, $index + 1), $meetings);
            $closings[] = $facts->registrationClosesAt === null ? null : $this->days->movedByDays($facts->registrationClosesAt, $shift);
        }

        return [$repeats, $closings];
    }

    /**
     * Whether a run has an event that is not canceled after one of its events: one with a meeting that starts
     * after the first meeting of that event.
     *
     * @param  int  $firstOfRun  The row key of the run's first event.
     * @param  int  $eventKey  The row key of the event.
     * @param  \DateTimeInterface  $firstStart  When the event's first meeting starts.
     */
    private function hasLaterInRun(int $firstOfRun, int $eventKey, \DateTimeInterface $firstStart): bool
    {
        return $this->connections->connection()->table('event_meetings')
            ->join('events', 'events.id', '=', 'event_meetings.event_id')
            ->where(static function (QueryBuilder $run) use ($firstOfRun): void {
                $run->where('events.id', $firstOfRun)->orWhere('events.first_of_run_event_id', $firstOfRun);
            })
            ->where('events.id', '<>', $eventKey)
            ->whereNull('events.canceled_at')
            ->where('event_meetings.starts_at', '>', \DateTimeImmutable::createFromInterface($firstStart)->format(self::MOMENT))
            ->exists();
    }

    /**
     * How many days each date lies after the first meeting, on the organization's calendar.
     *
     * @param  \DateTimeImmutable  $start  The first meeting, as the organization's clock shows it.
     * @param  list<string>  $days  The dates, `Y-m-d` there.
     * @return list<int>
     */
    private static function shifts(\DateTimeImmutable $start, array $days): array
    {
        $from = new \DateTimeImmutable($start->format('Y-m-d'), new \DateTimeZone('UTC'));

        return array_map(static fn (string $day): int => (int) $from->diff(new \DateTimeImmutable($day, new \DateTimeZone('UTC')))->days, $days);
    }
}
