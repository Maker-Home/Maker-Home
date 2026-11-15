<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\EventGround\CourseBook;
use App\Contracts\EventGround\EventCategoryBook;
use App\Contracts\EventGround\RoomBook;
use App\Enums\EventGround\AgeLine;
use App\Enums\Events\EventAskKind;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventKind;
use App\Enums\Events\EventPlaceKind;
use App\Http\Resources\Calendar\CalendarAgeLine;
use App\Http\Resources\Calendar\CalendarAsk;
use App\Http\Resources\Calendar\CalendarCancellation;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Http\Resources\Calendar\CalendarMeeting;
use App\Http\Resources\Calendar\CalendarMove;
use App\Http\Resources\Calendar\CalendarNamed;
use App\Http\Resources\Calendar\CalendarPlace;
use App\Http\Resources\Calendar\CalendarPrices;
use App\Http\Resources\Events\ManagedEvent;
use App\Http\Resources\Memberships\Money;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Services\EventGround\AgeLineCheck;
use App\Support\EventGround\AgeLines;
use App\Support\Events\CalendarViewer;
use Illuminate\Database\ConnectionInterface;

/**
 * The answers of the tags events and calendar (docs/design.md EVT-1, EVT-2, EVT-6, EVT-12, EVT-29), built
 * in one place from the records and what the rooms, categories and courses parts answer. The calendar's
 * answer names no person and never carries an online link; the admins' adds them to it.
 */
final readonly class EventAnswers
{
    /**
     * @param  EventBook  $book  The events, their meetings, categories and age lines.
     * @param  EventSeats  $seats  How the seats stand.
     * @param  AgeLineCheck  $ageLines  A line for every band.
     * @param  EventDays  $days  The day a meeting starts on, and whether an event is over.
     * @param  RoomBook  $rooms  The rooms' names.
     * @param  EventCategoryBook  $categories  The categories' names.
     * @param  CourseBook  $courses  The courses' names.
     * @param  ConnectionInterface  $database  Reads the last meeting of each run.
     */
    public function __construct(
        private EventBook $book,
        private EventSeats $seats,
        private AgeLineCheck $ageLines,
        private EventDays $days,
        private RoomBook $rooms,
        private EventCategoryBook $categories,
        private CourseBook $courses,
        private ConnectionInterface $database,
    ) {}

    /**
     * Events as the calendar answers them.
     *
     * @param  list<Event>  $events  The events.
     * @param  CalendarViewer  $viewer  Who reads them, for the price they would pay.
     * @return list<CalendarEvent> In the order given.
     */
    public function calendar(array $events, CalendarViewer $viewer): array
    {
        if ($events === []) {
            return [];
        }
        $meetings = $this->book->meetingsOf($events);
        $categoryKeys = $this->book->categoryKeysOf($events);
        $lines = $this->book->ageLinesOf($events);
        $seats = $this->seats->of($events);
        $rooms = $this->rooms->byKeys(array_values(array_unique(array_filter(array_map(static fn (Event $event): ?int => $event->room_id, $events), static fn (?int $key): bool => $key !== null))));
        $courses = $this->courses->byKeys(array_values(array_unique(array_filter(array_map(static fn (Event $event): ?int => $event->course_id, $events), static fn (?int $key): bool => $key !== null))));
        $categories = $this->categories->byKeys(array_values(array_unique(array_merge([], ...array_values($categoryKeys)))));

        return array_map(function (Event $event) use ($meetings, $categoryKeys, $lines, $seats, $rooms, $courses, $categories, $viewer): CalendarEvent {
            $own = $meetings[$event->id] ?? [];
            $course = $event->course_id === null ? null : ($courses[$event->course_id] ?? null);
            $room = $event->room_id === null ? null : ($rooms[$event->room_id] ?? null);
            $named = [];
            foreach ($categoryKeys[$event->id] ?? [] as $key) {
                if (isset($categories[$key])) {
                    $named[] = new CalendarNamed($categories[$key]->id, $categories[$key]->name);
                }
            }

            return new CalendarEvent(
                $event->publicId(),
                $event->title,
                $event->description,
                $event->course_id === null ? EventKind::GeneralEvent : EventKind::ClassOfCourse,
                $course === null ? null : new CalendarNamed($course->id, $course->name),
                $named,
                $event->audience,
                match ($event->place_kind) {
                    null => null,
                    EventPlaceKind::Room => new CalendarPlace(EventPlaceKind::Room, $room === null ? null : new CalendarNamed($room->id, $room->name), null),
                    EventPlaceKind::Online => new CalendarPlace(EventPlaceKind::Online, null, null),
                    EventPlaceKind::Elsewhere => new CalendarPlace(EventPlaceKind::Elsewhere, null, $event->place_words),
                },
                array_map(fn (EventMeeting $meeting): CalendarMeeting => new CalendarMeeting($meeting->publicId(), $meeting->starts_at, $meeting->ends_at, $this->days->dayOf($meeting->starts_at)), $own),
                $event->registration,
                $seats[$event->id],
                new CalendarPrices(
                    $event->memberPrice() === null ? null : Money::of($event->memberPrice()),
                    $event->nonmemberPrice() === null ? null : Money::of($event->nonmemberPrice()),
                    $event->materialsFee() === null ? null : Money::of($event->materialsFee()),
                ),
                $viewer->priceFor(),
                $this->asks($event, $lines[$event->id]),
                array_map(static fn (array $band): CalendarAgeLine => new CalendarAgeLine($band['band']->from, $band['band']->until, $band['line']), $this->ageLines->forEveryBand($lines[$event->id])),
                $event->waiver_asked,
                $this->book->isOver($own),
                $event->moved_at === null || $event->move_reason === null ? null : new CalendarMove($event->moved_at, $event->move_reason),
                $event->canceled_at === null || $event->cancel_reason === null ? null : new CalendarCancellation($event->canceled_at, $event->cancel_reason),
            );
        }, $events);
    }

    /**
     * Events as the admins who run them read them.
     *
     * @param  list<Event>  $events  The events.
     * @param  CalendarViewer  $viewer  Who reads them, for the price they would pay.
     * @return list<ManagedEvent> In the order given.
     */
    public function managed(array $events, CalendarViewer $viewer): array
    {
        $calendar = $this->calendar($events, $viewer);
        $runEnds = $this->runEnds($events);
        $firsts = [];
        $firstKeys = array_values(array_unique(array_filter(array_map(static fn (Event $event): ?int => $event->first_of_run_event_id, $events), static fn (?int $key): bool => $key !== null)));
        foreach ($this->book->byKeys($firstKeys) as $first) {
            $firsts[$first->id] = $first->publicId();
        }

        return array_map(static fn (Event $event, CalendarEvent $answer): ManagedEvent => new ManagedEvent(
            $answer,
            $event->state(),
            $event->online_link,
            $event->length_seconds,
            $event->created_at,
            $event->published_at,
            $event->first_of_run_event_id === null ? null : ($firsts[$event->first_of_run_event_id] ?? null),
            $runEnds[$event->first_of_run_event_id ?? $event->id] ?? null,
        ), $events, $calendar);
    }

    /**
     * What an event asks of a person who comes, in the server's words (decision 19 of the plan).
     *
     * @param  Event  $event  The event.
     * @param  AgeLines  $lines  Its age lines.
     * @return list<CalendarAsk>
     */
    private function asks(Event $event, AgeLines $lines): array
    {
        $asks = [];
        if ($event->audience === EventAudience::Members) {
            $asks[] = new CalendarAsk(EventAskKind::MembersOnly, 'It is for members only.');
        }
        foreach ($this->ageLines->forEveryBand($lines) as $band) {
            $ages = $band['band']->until === null ? "aged {$band['band']->from} and over" : "aged {$band['band']->from} to ".($band['band']->until - 1);
            if ($band['line'] === AgeLine::WithGuardian) {
                $asks[] = new CalendarAsk(EventAskKind::Age, "People {$ages} come with a guardian.");
            } elseif ($band['line'] === AgeLine::NotAtAll) {
                $asks[] = new CalendarAsk(EventAskKind::Age, "It is not open to people {$ages}.");
            }
        }
        if ($event->waiver_asked) {
            $asks[] = new CalendarAsk(EventAskKind::Waiver, 'It asks that you have signed the liability waiver.');
        }

        return $asks;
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
        $rows = $this->database->table('event_meetings')
            ->join('events', 'events.id', '=', 'event_meetings.event_id')
            ->whereNull('events.canceled_at')
            ->whereIn('events.first_of_run_event_id', $firsts)
            ->groupBy('events.first_of_run_event_id')
            ->select(['events.first_of_run_event_id as first', $this->database->raw('max(event_meetings.starts_at) as last_start')])
            ->get();
        $lastOfRepeats = [];
        foreach ($rows as $row) {
            /** @var object{first: int, last_start: string} $row */
            $lastOfRepeats[(int) $row->first] = $row->last_start;
        }
        if ($lastOfRepeats === []) {
            return [];
        }
        $ownLast = $this->database->table('event_meetings')
            ->join('events', 'events.id', '=', 'event_meetings.event_id')
            ->whereNull('events.canceled_at')
            ->whereIn('events.id', array_keys($lastOfRepeats))
            ->groupBy('events.id')
            ->select(['events.id as first', $this->database->raw('max(event_meetings.starts_at) as last_start')])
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
