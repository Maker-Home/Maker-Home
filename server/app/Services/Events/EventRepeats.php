<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\EventGround\AreaBook;
use App\Contracts\EventGround\CourseBook;
use App\Contracts\EventGround\EventCategoryBook;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\EventState;
use App\Enums\Events\RecurrenceFrequency;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Support\Api\StandardRefusals;
use App\Support\Events\EventFacts;
use App\Support\Events\EventPictureRefused;
use App\Support\Events\MeetingSpan;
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
 * copy none. A repeat of a general event is given the tax classes its seat and its materials fee are set
 * apart in, with their advice, as it is given its prices (PAY-67); a class's are its course's.
 */
final readonly class EventRepeats
{
    /** The most events one repeat makes, a year of days. */
    public const int MOST_EVENTS = RecurrenceRule::MOST_EVENTS;

    /** How a moment is written into a query, with its microseconds and its offset. */
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction the repeats are made in. Its default connection is asked at each call.
     * @param  EventBook  $book  The events.
     * @param  EventDays  $days  The organization's calendar.
     * @param  AreaBook  $areas  Whether the area is retired.
     * @param  EventCategoryBook  $categories  Whether a category is retired.
     * @param  CourseBook  $courses  Whether the course is retired.
     * @param  EventInstructors  $instructors  Who teaches the event, named on each repeat.
     * @param  EventPictures  $pictures  The event's picture, copied to each repeat.
     * @param  EventTaxClasses  $taxClasses  The classes a general event's lines are set apart in, carried to each repeat.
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
        private EventTaxClasses $taxClasses,
    ) {}

    /**
     * Repeat an event by a recurrence, in the parts the request gives.
     *
     * @param  Event  $event  The event repeated.
     * @param  RecurrenceFrequency  $frequency  How often.
     * @param  int  $interval  Every so many of them, from 1 to 99.
     * @param  list<string>  $byDay  The weekdays of a weekly repeat, which left empty is the first meeting's; or the one numbered weekday of a monthly one; empty for none.
     * @param  list<int>  $byMonthDay  The one day of the month of a monthly repeat; empty for none.
     * @param  ?int  $count  How many events it holds, the event repeated among them; null where it ends on a day.
     * @param  ?string  $until  The day it ends, `Y-m-d` where the organization is; null where it ends by a count.
     * @param  bool  $allowDoubleBooking  Whether repeats at a time the area is held are made all the same.
     * @return list<Event>|Refusal The events made, in order; a refusal: `eventCanceled`; `eventIncomplete`
     *                             naming `meetings` for an event with no meeting to repeat, or
     *                             `instructors` for a published class whose repeats nobody would teach;
     *                             `unknownReference` for an area, a category or a course retired since;
     *                             `malformed` naming the field of `recurrence` a rule the organization does
     *                             not offer from the first meeting fails, more than 366 events among them,
     *                             or `recurrence` for an event of a run with a later event that is not
     *                             canceled; `areaClash` naming `recurrence`, unless a double booking is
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
        foreach ($this->categories->byKeys($facts->categoryKeys) as $category) {
            if ($category->retired) {
                return EventBook::unknown('categoryIds', 'The event names a deleted category: change its categories first.');
            }
        }
        if ($facts->courseKey !== null && ($this->courses->byKeys([$facts->courseKey])[$facts->courseKey] ?? null)?->retired !== false) {
            return EventBook::unknown('courseId', 'The event\'s course is deleted.');
        }
        $place = EventBook::storedPlace($event);
        if ($place?->areaKey !== null && ($this->areas->byKeys([$place->areaKey])[$place->areaKey] ?? null)?->retired !== false) {
            return EventBook::unknown('place.areaId', 'The event\'s area is retired: give it another place first.');
        }
        // Asked here so that a rule refused copies no picture; worked out again under the locks below.
        $planned = $this->planned($meetings, $facts, $frequency, $interval, $byDay, $byMonthDay, $count, $until);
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
            return $this->connections->connection()->transaction(function () use ($event, $facts, $frequency, $interval, $byDay, $byMonthDay, $count, $until, $firstOfRun, $published, $access, $allowDoubleBooking, $picture): array|Refusal {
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
                // The event's times and place as they stand under the locks: a move that this repeat waited on
                // has moved them since they were first read.
                $meetings = $this->book->meetingsOf([$locked])[$locked->id] ?? [];
                $planned = $this->planned($meetings, $facts, $frequency, $interval, $byDay, $byMonthDay, $count, $until);
                if ($planned instanceof Refusal) {
                    return $planned;
                }
                [$rule, $repeats, $closings] = $planned;
                $place = EventBook::storedPlace($locked);
                if ($this->hasLaterInRun($firstOfRun, $locked->id, $meetings[0]->starts_at)) {
                    return StandardRefusals::malformed(['recurrence' => 'This event has later events in its run. Repeat the last of them.']);
                }
                $teachers = $this->instructors->carriedToRepeats($locked);
                if ($published && $locked->course_id !== null && $teachers === []) {
                    return new Refusal(RefusalCode::EventIncomplete, 'You can\'t repeat this class until it has an instructor.', 'The class is published and nobody would teach its repeats.', [EventBook::INSTRUCTORS => EventBook::NEEDS_INSTRUCTOR]);
                }
                if ($place?->areaKey !== null) {
                    $clash = $this->book->areaClash($place->areaKey, array_merge(...$repeats), [], 'recurrence');
                    if ($clash !== null && ! $allowDoubleBooking) {
                        return $clash;
                    }
                }
                // The run's rule, from the first meeting of the event repeated, in place of any it had.
                $first->recurrence = $rule;
                $first->save();
                $made = [];
                foreach ($repeats as $index => $spans) {
                    // Registration closes as long before each repeat as it closes before the event repeated, and
                    // each repeat's registrations open what the event's open (R412).
                    $repeat = $this->book->make($facts->closingAt($closings[$index]), $place, $spans, $firstOfRun, $published, $access);
                    $this->taxClasses->carryToRepeat($locked, $repeat);
                    if ($picture !== null) {
                        $this->pictures->giveCopy($repeat, $picture);
                    }
                    $made[] = $repeat;
                }
                $this->instructors->nameOnNew($made, $teachers);

                return $made;
            });
        } catch (EventPictureRefused $refused) {
            return $refused->refusal instanceof Refusal ? $refused->refusal : $refused->refusal->refusal();
        }
    }

    /**
     * The rule and each repeat's meetings and close of registration, from the event's meetings.
     *
     * @param  list<EventMeeting>  $meetings  The event's meetings, the first first.
     * @param  EventFacts  $facts  The event's facts, its close of registration among them.
     * @param  RecurrenceFrequency  $frequency  How often.
     * @param  int  $interval  Every so many of them.
     * @param  list<string>  $byDay  The weekdays, which left empty for a weekly repeat is the first meeting's.
     * @param  list<int>  $byMonthDay  The day of the month.
     * @param  ?int  $count  How many events it holds.
     * @param  ?string  $until  The day it ends.
     * @return array{0: string, 1: list<list<MeetingSpan>>, 2: list<?\DateTimeImmutable>}|Refusal The rule's text, each repeat's meetings and each one's close of registration; a refusal: `eventIncomplete` naming `meetings` for an event with none, or `malformed` as {@see RecurrenceRule::days()} gives it.
     */
    private function planned(array $meetings, EventFacts $facts, RecurrenceFrequency $frequency, int $interval, array $byDay, array $byMonthDay, ?int $count, ?string $until): array|Refusal
    {
        if ($meetings === []) {
            return new Refusal(RefusalCode::EventIncomplete, 'This event has no meeting to repeat.', 'The event has no meeting.', ['meetings' => 'It needs a meeting to repeat.']);
        }
        $start = $this->days->local($meetings[0]->starts_at);
        if ($frequency === RecurrenceFrequency::Weekly && $byDay === []) {
            $byDay = [RecurrenceRule::WEEKDAYS[(int) $start->format('N') - 1]];
        }
        $recurrence = new Recurrence($frequency, $interval, $byDay, $byMonthDay, $count, $until, $start);
        $days = RecurrenceRule::days($recurrence);
        if ($days instanceof Refusal) {
            return $days;
        }
        $repeats = [];
        $closings = [];
        foreach (self::shifts($start, $days) as $index => $shift) {
            $repeats[] = array_map(fn (EventMeeting $meeting): MeetingSpan => new MeetingSpan($this->days->movedByDays($meeting->starts_at, $shift), $this->days->movedByDays($meeting->ends_at, $shift), $index + 1), $meetings);
            $closings[] = $facts->registrationClosesAt === null ? null : $this->days->movedByDays($facts->registrationClosesAt, $shift);
        }

        return [RecurrenceRule::text($recurrence), $repeats, $closings];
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
