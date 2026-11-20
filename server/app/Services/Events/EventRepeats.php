<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\EventGround\AreaBook;
use App\Contracts\EventGround\CourseBook;
use App\Contracts\EventGround\EventCategoryBook;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\EventRepeatPattern;
use App\Enums\Events\EventState;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Support\Api\StandardRefusals;
use App\Support\Events\EventPictureRefused;
use App\Support\Events\MeetingSpan;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Repeating an event as one act (docs/design.md EVT-15; decision 10 of the plan): up to 52 events, each an
 * event of its own in the state of the one repeated, each naming the first event of its run, with every
 * meeting moved by whole days on the organization's calendar and kept at its time of day there, across a
 * change of the clocks. No seconds are added and no job makes events.
 *
 * Three patterns: every one to eight weeks; each month on the same numbered weekday as the first meeting,
 * such as the second Saturday, which a fifth weekday cannot be; and each month on the last such weekday.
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
    /** The most repeats one act makes. */
    public const int MOST_TIMES = 52;

    /** The most weeks between two repeats. */
    public const int MOST_WEEKS = 8;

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
     * Repeat an event.
     *
     * @param  Event  $event  The event repeated.
     * @param  EventRepeatPattern  $pattern  How.
     * @param  int  $weeks  The weeks between repeats, for every so many weeks; from 1 to 8.
     * @param  int  $times  How many repeats, from 1 to 52.
     * @param  bool  $allowDoubleBooking  Whether repeats at a time the area is held are made all the same.
     * @return list<Event>|Refusal The events made, in order; a refusal: `eventCanceled`; `eventIncomplete`
     *                             naming `meetings` for an event with no meeting to repeat, or
     *                             `instructors` for a published class whose repeats nobody would teach;
     *                             `unknownReference` for an area, a category or a course retired since;
     *                             `malformed` naming `pattern` for a fifth weekday repeated as the same
     *                             one; `areaClash` naming `pattern`, unless a double booking is allowed;
     *                             `unavailable` where the event's picture cannot be read or kept again now.
     */
    public function repeat(Event $event, EventRepeatPattern $pattern, int $weeks, int $times, bool $allowDoubleBooking = false): array|Refusal
    {
        if ($event->canceled_at !== null) {
            return EventBook::canceled();
        }
        $meetings = $this->book->meetingsOf([$event])[$event->id] ?? [];
        if ($meetings === []) {
            return new Refusal(RefusalCode::EventIncomplete, 'This event has no meeting to repeat.', 'The event has no meeting.', ['meetings' => 'It needs a meeting to repeat.']);
        }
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
        $shifts = $this->shifts($this->days->local($meetings[0]->starts_at), $pattern, $weeks, $times);
        if ($shifts instanceof Refusal) {
            return $shifts;
        }
        $repeats = [];
        $closings = [];
        foreach ($shifts as $index => $days) {
            $repeats[] = array_map(fn (EventMeeting $meeting): MeetingSpan => new MeetingSpan($this->days->movedByDays($meeting->starts_at, $days), $this->days->movedByDays($meeting->ends_at, $days), $index + 1), $meetings);
            $closings[] = $facts->registrationClosesAt === null ? null : $this->days->movedByDays($facts->registrationClosesAt, $days);
        }
        $firstOfRun = $event->first_of_run_event_id ?? $event->id;
        $published = $event->state() === EventState::Published;
        $access = $this->book->accessOf([$event])[$event->id];
        $picture = $this->pictures->copyOf($event);
        if ($picture instanceof Refusal) {
            return $picture;
        }

        try {
            return $this->connections->connection()->transaction(function () use ($event, $repeats, $closings, $place, $facts, $firstOfRun, $published, $access, $allowDoubleBooking, $picture): array|Refusal {
                // Read under the event's lock, so a change to who teaches it lands before or after the repeats.
                $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
                $teachers = $this->instructors->carriedToRepeats($locked);
                if ($published && $locked->course_id !== null && $teachers === []) {
                    return new Refusal(RefusalCode::EventIncomplete, 'You can\'t repeat this class until it has an instructor.', 'The class is published and nobody would teach its repeats.', [EventBook::INSTRUCTORS => EventBook::NEEDS_INSTRUCTOR]);
                }
                if ($place?->areaKey !== null) {
                    $clash = $this->book->areaClash($place->areaKey, array_merge(...$repeats), null, 'pattern');
                    if ($clash !== null && ! $allowDoubleBooking) {
                        return $clash;
                    }
                }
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
     * How many days each repeat lies after the event, on the organization's calendar.
     *
     * @param  \DateTimeImmutable  $first  The event's first meeting, as the organization's clock shows it.
     * @param  EventRepeatPattern  $pattern  How.
     * @param  int  $weeks  The weeks between repeats, for every so many weeks.
     * @param  int  $times  How many repeats.
     * @return list<int>|Refusal A refusal with code `malformed` naming `pattern` for a fifth weekday
     *                           repeated as the same numbered one.
     */
    private function shifts(\DateTimeImmutable $first, EventRepeatPattern $pattern, int $weeks, int $times): array|Refusal
    {
        $day = (int) $first->format('j');
        $ordinal = intdiv($day - 1, 7) + 1;
        if ($pattern === EventRepeatPattern::MonthlySameWeekday && $ordinal === 5) {
            return StandardRefusals::malformed(['pattern' => 'A fifth weekday repeats only as the last such weekday of each month.']);
        }
        $start = new \DateTimeImmutable($first->format('Y-m-d').' 12:00', new \DateTimeZone('UTC'));
        $weekday = (int) $first->format('N');
        $shifts = [];
        for ($repeat = 1; $repeat <= $times; $repeat++) {
            if ($pattern === EventRepeatPattern::EveryWeeks) {
                $shifts[] = 7 * $weeks * $repeat;

                continue;
            }
            $month = $start->modify('first day of this month')->modify("+{$repeat} months");
            $target = $pattern === EventRepeatPattern::MonthlyLastWeekday
                ? self::lastWeekday($month, $weekday)
                : self::firstWeekday($month, $weekday)->modify('+'.(7 * ($ordinal - 1)).' days');
            $shifts[] = (int) round(($target->getTimestamp() - $start->getTimestamp()) / 86400);
        }

        return $shifts;
    }

    /**
     * The first day of a month that falls on a weekday.
     *
     * @param  \DateTimeImmutable  $month  The month's first day, at noon in UTC.
     * @param  int  $weekday  The weekday, 1 for Monday to 7 for Sunday.
     */
    private static function firstWeekday(\DateTimeImmutable $month, int $weekday): \DateTimeImmutable
    {
        $offset = ($weekday - (int) $month->format('N') + 7) % 7;

        return $month->modify("+{$offset} days");
    }

    /**
     * The last day of a month that falls on a weekday.
     *
     * @param  \DateTimeImmutable  $month  The month's first day, at noon in UTC.
     * @param  int  $weekday  The weekday, 1 for Monday to 7 for Sunday.
     */
    private static function lastWeekday(\DateTimeImmutable $month, int $weekday): \DateTimeImmutable
    {
        $last = $month->modify('last day of this month');
        $offset = ((int) $last->format('N') - $weekday + 7) % 7;

        return $last->modify("-{$offset} days");
    }
}
