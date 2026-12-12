<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\Events\AreaRepository;
use App\Contracts\Events\MeetingAttendance;
use App\Contracts\Events\RegisteredPeople;
use App\Enums\Events\EventRange;
use App\Http\Resources\Events\EventRangeCount;
use App\Http\Resources\Events\EventRangeCounts;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Events\EventAccess;
use App\Support\Events\EventInput;
use App\Support\Events\EventLinkInput;
use App\Support\Events\EventRangeRefused;
use App\Support\Events\EventSchedule;
use App\Support\Events\EventsSettings;
use App\Support\Events\MeetingAreaInput;
use App\Support\Events\MeetingInput;
use App\Support\Events\MeetingSpan;
use App\Support\Events\RecurrenceRule;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * A cancel, a move, a change of facts or a setting of instructors or links of several events of a run as one act
 * (docs/design.md EVT-15, EVT-8, EVT-1, EVT-11), each event changed by the rules of one event: this event, this
 * and following events, or all events, the usual calendars' three choices. The run is the events that name
 * its first event, and that event. An event that keeps a recurrence is a run though no other event is made
 * yet, as one that never ends may be, so a cancel of this and following events can end its rule.
 *
 * This and following events are the event named and every event of its run whose first meeting starts after
 * the named event's first meeting starts; all events are every event of the run. From either, an event that
 * has started, is canceled or holds attendance is left as it is, the event named included. A range of more
 * than {@see MOST_EVENTS} events is refused. Each event of the range is canceled or moved by the rules of one
 * event ({@see EventRepository::cancel()}, {@see EventRepository::schedule()}), so each announces its own hook, and what
 * follows from that hook, every registration canceled and refunded or each person told and keeping the seat,
 * is that hook's, carried out after the commit by the worker. Nothing here moves money or sends a notice.
 *
 * The range is one change: the first refusal of any of its events undoes every event changed before it, and
 * is the answer. Locks are taken in one order: the run's first event and then the event named, which the
 * version check of the call locks before the code runs ({@see EventRecordResource}), the order every write
 * that takes two events of one run takes them in; then, in one statement, the other events of the range,
 * lower key first, and any event a repeat added to the run while that statement waited, whose keys are
 * higher; then, for a move, the area. Each event's own act locks its row again, which it holds already.
 * A range named from an event it leaves as it is changes nothing and is refused: a move is measured from
 * the event named, so the others would be moved again at each send.
 *
 * A cancel past the event named ends the run's recurrence ({@see RecurrenceRule::endingOn()}): this and
 * following events on the day before the named event, all events on the day before the first event of the
 * run that has not started, or on the day of its latest event where none is left; written only where it is
 * earlier than the end the rule has. A move of this and following events or of all events that moves the
 * events to other days starts the rule again from the events the choice moved, as the usual calendars
 * make them a series of their own ({@see RecurrenceRule::movedTo()}): the rule then gives the days they fall
 * on after the move, and a move to days its patterns cannot say is refused whole.
 */
final readonly class EventRanges
{
    /**
     * The most events one range changes: a run kept made ahead holds at most 366 events that have not started,
     * since the days ahead it is kept made are 366 at most ({@see EventsSettings::MOST_RECURRENCE_DAYS_AHEAD}).
     */
    public const int MOST_EVENTS = 400;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction the range is changed in. Its default connection is asked at each call.
     * @param  EventRepository  $repository  Each event's own cancel and move, and the check of the area.
     * @param  EventDays  $days  The time now, and a moment's day where the organization is.
     * @param  MeetingAttendance  $attendance  Which meetings hold attendance, so their events are left as they are.
     * @param  AreaRepository  $areas  The areas a move names.
     * @param  RegisteredPeople  $people  How many people hold a registration on the events of each range.
     * @param  EventInstructors  $instructors  Who teaches each event of a range.
     * @param  EventLinks  $links  The links each event of a range lists.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private EventRepository $repository,
        private EventDays $days,
        private MeetingAttendance $attendance,
        private AreaRepository $areas,
        private RegisteredPeople $people,
        private EventInstructors $instructors,
        private EventLinks $links,
    ) {}

    /**
     * Cancel an event, or a range of its run, with one reason.
     *
     * @param  Event  $event  The event named; it is given the stored values after the change.
     * @param  EventRange  $range  Which events.
     * @param  string  $reason  Why, as people will read it.
     * @return Event|Refusal A refusal: `eventEnded` for the event named alone, over; `invalidArgument` naming `range`
     *                       for an event of no run, or a range of more than {@see MOST_EVENTS} events.
     */
    public function cancel(Event $event, EventRange $range, string $reason): Event|Refusal
    {
        if ($range === EventRange::ThisEvent) {
            return $this->repository->cancel($event, $reason);
        }

        try {
            return $this->connections->connection()->transaction(function () use ($event, $range, $reason): Event {
                [$run, $reached] = $this->lockedRange($event, $range);
                foreach ($reached as $one) {
                    $canceled = $this->repository->cancel($one, $reason);
                    if ($canceled instanceof Refusal) {
                        throw new EventRangeRefused($canceled);
                    }
                }
                $this->endRule($event, $range, $run);

                return $this->asStored($event);
            });
        } catch (EventRangeRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Give an event, or a range of its run, the meetings and place sent for the event named. Each other event
     * of the range gets the same meetings moved by its own distance in days from the event named, on the
     * organization's calendar, each meeting's areas with their parts moved alike, the same place and the
     * reason, its meeting rows kept in order, extra ones removed and missing ones added. Every new meeting of
     * the range is checked against the areas it names at once, the range's own events not counted, so a clash
     * among them is found too.
     *
     * @param  Event  $event  The event named; it is given the stored values after the change.
     * @param  EventRange  $range  Which events.
     * @param  EventSchedule  $schedule  The event named's meetings, place and reason.
     * @param  bool  $allowDoubleBooking  Whether a meeting at a time its area is held is saved all the same.
     * @return Event|Refusal A refusal as {@see EventRepository::schedule()} gives one for any event of the range;
     *                       for an event named that the range leaves as it is, the refusal its own move
     *                       gives (`eventCanceled`, `eventEnded`, `meetingHasAttendance`), or else
     *                       `invalidArgument` naming `range`; `invalidArgument` naming `range` for an event of no run,
     *                       or a range of more than {@see MOST_EVENTS} events; `invalidArgument` naming `meetings`
     *                       for a move the run's repeat cannot be said on.
     */
    public function schedule(Event $event, EventRange $range, EventSchedule $schedule, bool $allowDoubleBooking = false): Event|Refusal
    {
        if ($range === EventRange::ThisEvent) {
            return $this->repository->schedule($event, $schedule, $allowDoubleBooking);
        }

        try {
            return $this->connections->connection()->transaction(function () use ($event, $range, $schedule, $allowDoubleBooking): Event {
                [$run, $reached] = $this->lockedRange($event, $range);
                if (! in_array($event->id, array_map(static fn (Event $one): int => $one->id, $reached), true)) {
                    // Left as it is, the event named would keep its old times, from which the others are moved.
                    $alone = $this->repository->wouldSchedule($event, $schedule);
                    throw new EventRangeRefused($alone instanceof Refusal ? $alone : self::namedLeft());
                }
                $meetings = $this->repository->meetingsOf([$event, ...$reached]);
                $oldFirst = ($meetings[$event->id] ?? [])[0] ?? null;
                $lengthSeconds = $this->repository->rulesOf($event)->lengthSeconds;
                $sent = $schedule->meetings;
                usort($sent, static fn (MeetingInput $one, MeetingInput $other): int => $one->startsAt <=> $other->startsAt);
                $rule = $oldFirst === null || $sent === [] ? null : $this->movedRule($event, $run, $oldFirst, $sent[0]->startsAt, $reached);
                $plans = [];
                $wanted = [];
                foreach ($reached as $one) {
                    if ($one->id === $event->id) {
                        $plans[] = [$one, $schedule];
                        $wanted = $this->withSpans($wanted, $sent, $lengthSeconds, $one->id);

                        continue;
                    }
                    $own = $meetings[$one->id] ?? [];
                    if ($oldFirst === null || $own === []) {
                        // Without a first meeting on either side there is no distance to move it by.
                        continue;
                    }
                    $distance = $this->daysBetween($oldFirst->starts_at, $own[0]->starts_at);
                    $inputs = [];
                    foreach ($sent as $index => $input) {
                        $end = $input->endsAt ?? self::endOf($input->startsAt, $lengthSeconds);
                        $move = fn (\DateTimeImmutable $moment): \DateTimeImmutable => $this->days->movedByDays($moment, $distance);
                        $areas = array_map(static fn (MeetingAreaInput $area): MeetingAreaInput => new MeetingAreaInput($area->areaId, $area->startsAt === null ? null : $move($area->startsAt), $area->endsAt === null ? null : $move($area->endsAt)), $input->areas);
                        $inputs[] = new MeetingInput(($own[$index] ?? null)?->public_id, $move($input->startsAt), $end === null ? null : $move($end), $areas);
                    }
                    $plans[] = [$one, new EventSchedule($inputs, $schedule->place, $schedule->reason)];
                    $wanted = $this->withSpans($wanted, $inputs, $lengthSeconds, $one->id);
                }
                if ($plans !== []) {
                    $clash = $this->repository->areaClashes($wanted, array_map(static fn (array $plan): int => $plan[0]->id, $plans), 'meetings');
                    if ($clash !== null && ! $allowDoubleBooking) {
                        throw new EventRangeRefused($clash);
                    }
                }
                foreach ($plans as [$one, $own]) {
                    // The range's one check of the area answered above: each event's own is the caller's to allow.
                    $moved = $this->repository->schedule($one, $own, true);
                    if ($moved instanceof Refusal) {
                        throw new EventRangeRefused($moved);
                    }
                }
                if ($rule !== null) {
                    $first = Event::query()->whereKey($event->first_of_run_event_id ?? $event->id)->firstOrFail();
                    $first->recurrence = $rule;
                    $first->save();
                }

                return $this->asStored($event);
            });
        } catch (EventRangeRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Change the facts of an event, or of a range of its run, with the facts sent: each event of the range is
     * changed by the rules of one event ({@see EventRepository::change()}), so a published one announces its own
     * `event.changed` with the fields that changed on it, and a class is refused what is set on its course.
     * What its registrations open, where sent, is then given to each event of the range whole
     * ({@see EventRepository::setAccess()}), written apart from its other facts; sent with no fact, it is set
     * alone, and the facts as they stand are not judged again. An event named that is canceled is
     * refused as its own change is. One refusal changes no event, neither its facts nor its access.
     *
     * @param  Event  $event  The event named; it is given the stored values after the change.
     * @param  EventRange  $range  Which events.
     * @param  EventInput  $input  What changes.
     * @param  ?\Closure(Person): bool  $reaches  Whether the caller reaches a person, for the words of a
     *                                            refusal; null to name nobody.
     * @param  ?EventAccess  $access  What the registrations of each event of the range open from now, each
     *                                place one the caller may see; null to leave it as it is.
     * @param  ?\Closure(EventAccess, EventAccess): (EventAccess|Refusal)  $keep  What each event is given of
     *                                                                            `$access`, from its own arrangement
     *                                                                            read under its lock and `$access`, or
     *                                                                            its refusal; null to give each
     *                                                                            `$access` as it is.
     * @return Event|Refusal A refusal as {@see EventRepository::change()} or {@see EventRepository::setAccess()} gives one
     *                       for any event of the range; `invalidArgument` naming `range` for an event of no run, or
     *                       a range of more than {@see MOST_EVENTS} events.
     */
    public function change(Event $event, EventRange $range, EventInput $input, ?\Closure $reaches = null, ?EventAccess $access = null, ?\Closure $keep = null): Event|Refusal
    {
        $change = function (Event $one) use ($input, $reaches, $access, $keep): Event|Refusal {
            if ($access !== null && $input->hasNoDetail()) {
                // The access alone: the facts, as they stand, are not judged again.
                return $this->repository->setAccess($one, $access, $keep);
            }
            $changed = $this->repository->change($one, $input, $reaches);

            return $changed instanceof Refusal || $access === null ? $changed : $this->repository->setAccess($one, $access, $keep);
        };
        if ($range !== EventRange::ThisEvent) {
            return $this->eachOf($event, $range, $change);
        }

        try {
            // The facts are written before the access, so a refusal of the access undoes them.
            return $this->connections->connection()->transaction(static function () use ($event, $change): Event {
                $changed = $change($event);
                if ($changed instanceof Refusal) {
                    throw new EventRangeRefused($changed);
                }

                return $changed;
            });
        } catch (EventRangeRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Set who teaches an event, or each event of a range of its run, whole: each event's list is replaced by
     * the people sent, by the rules of one event ({@see EventInstructors::set()}), so a person named newly on
     * a class who is not on its course's list is refused for any event of the range. An event named that is
     * canceled is refused as its own setting is.
     *
     * @param  Event  $event  The event named; it is given the stored values after the change.
     * @param  EventRange  $range  Which events.
     * @param  list<Person>  $people  Who teaches each from now, each once, eight at most, in the order sent.
     * @return Event|Refusal A refusal as {@see EventInstructors::set()} gives one for any event of the range;
     *                       `invalidArgument` naming `range` for an event of no run, or a range of more than
     *                       {@see MOST_EVENTS} events.
     */
    public function setInstructors(Event $event, EventRange $range, array $people): Event|Refusal
    {
        $set = fn (Event $one): Event|Refusal => ($refused = $this->instructors->set($one, $people)) instanceof Refusal ? $refused : $one;
        if ($range === EventRange::ThisEvent) {
            return $set($event);
        }

        return $this->eachOf($event, $range, $set);
    }

    /**
     * Set the links of an event, or of each event of a range of its run, whole: each event's list is replaced by
     * the links sent, by the rules of one event ({@see EventLinks::setBy()}), which asks the permission of each
     * event, so a caller who may not set any one event of the range sets none. An event named that is canceled
     * is refused as its own setting is.
     *
     * @param  Event  $event  The event named; it is given the stored values after the change.
     * @param  EventRange  $range  Which events.
     * @param  list<EventLinkInput>  $links  The links of each from now, in order, twenty at most.
     * @param  Caller  $caller  Who sets them.
     * @return Event|Refusal A refusal as {@see EventLinks::setBy()} gives one for any event of the range;
     *                       `invalidArgument` naming `range` for an event of no run, or a range of more than
     *                       {@see MOST_EVENTS} events.
     */
    public function setLinks(Event $event, EventRange $range, array $links, Caller $caller): Event|Refusal
    {
        $set = fn (Event $one): Event|Refusal => ($refused = $this->links->setBy($caller, $one, $links, $one->id === $event->id)) instanceof Refusal ? $refused : $one;
        if ($range === EventRange::ThisEvent) {
            return $set($event);
        }

        return $this->eachOf($event, $range, $set);
    }

    /**
     * Do one event's act to each event of a range, lower key first, in one transaction under the range's
     * locks, the first refusal undoing every event changed before it.
     *
     * @param  Event  $event  The event named.
     * @param  EventRange  $range  This and following events, or all events.
     * @param  \Closure(Event): (Event|Refusal)  $act  One event's act.
     * @return Event|Refusal The event named as stored after the change, or the first refusal.
     */
    private function eachOf(Event $event, EventRange $range, \Closure $act): Event|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($event, $range, $act): Event {
                [, $reached] = $this->lockedRange($event, $range);
                if ($event->canceled_at !== null) {
                    throw new EventRangeRefused(EventRepository::canceled());
                }
                foreach ($reached as $one) {
                    $done = $act($one);
                    if ($done instanceof Refusal) {
                        throw new EventRangeRefused($done);
                    }
                }

                return $this->asStored($event);
            });
        } catch (EventRangeRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * What a cancel or a move of each event would change for each of the three choices, for the confirm the
     * screens show before the press, read for them all in a number of statements that does not grow with them.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, EventRangeCounts> By the events' row keys.
     */
    public function countsOf(array $events): array
    {
        if ($events === []) {
            return [];
        }
        $firsts = array_values(array_unique(array_map(static fn (Event $event): int => $event->first_of_run_event_id ?? $event->id, $events)));
        $runs = $this->runsOf($firsts);
        $ranges = [];
        foreach ($events as $event) {
            $first = $event->first_of_run_event_id ?? $event->id;
            $run = $runs[$first] ?? [];
            if (self::isRun($event, $run)) {
                foreach ([EventRange::ThisAndFollowing, EventRange::AllEvents] as $range) {
                    $ranges["{$event->id}.{$range->value}"] = $this->reach($event->id, $range, $run);
                }
            }
        }
        $held = $this->holdingAttendance(array_values(array_unique(array_merge([], ...array_values($ranges)))));
        $meetings = $this->repository->meetingsOf($events);
        $sets = [];
        foreach ($events as $event) {
            $alone = $event->canceled_at === null && ! $this->repository->isOver($meetings[$event->id] ?? []);
            $sets["{$event->id}.".EventRange::ThisEvent->value] = $alone ? [$event->id] : [];
        }
        foreach ($ranges as $name => $keys) {
            $sets[$name] = array_values(array_diff($keys, $held));
        }
        $people = $this->people->countBySet($sets);
        $counts = [];
        foreach ($events as $event) {
            $count = static function (EventRange $range) use ($event, $sets, $people): ?EventRangeCount {
                $name = "{$event->id}.{$range->value}";

                return isset($sets[$name]) ? new EventRangeCount(count($sets[$name]), $people[$name]) : null;
            };
            $counts[$event->id] = new EventRangeCounts(
                $count(EventRange::ThisEvent) ?? new EventRangeCount(0, 0),
                $count(EventRange::ThisAndFollowing),
                $count(EventRange::AllEvents),
            );
        }

        return $counts;
    }

    /**
     * The events of a range, locked, with the run as it stands under the locks, in the open transaction.
     *
     * @param  Event  $event  The event named, locked by the version check of the call.
     * @param  EventRange  $range  This and following events, or all events.
     * @return array{0: array<int, array{canceled: bool, firstStart: ?\DateTimeImmutable}>, 1: list<Event>} The run by its events' row keys, and the events of the range to change, lower key first.
     *
     * @throws EventRangeRefused With code `invalidArgument` naming `range` for an event of no run, or a range of
     *                           more than {@see MOST_EVENTS} events.
     */
    private function lockedRange(Event $event, EventRange $range): array
    {
        $first = $event->first_of_run_event_id ?? $event->id;
        $run = $this->runsOf([$first])[$first];
        if (! self::isRun($event, $run)) {
            throw new EventRangeRefused(StandardRefusals::invalidArgument(['range' => 'This event is not part of a run.']));
        }
        $reach = self::atMost($this->reach($event->id, $range, $run));
        $others = array_values(array_diff(array_unique([...$reach, $first]), [$event->id]));
        /** @var array<int, Event> $locked */
        $locked = $this->lockAll($others);
        // Read again under the locks: a repeat that waited on the run's first event has added its events since,
        // each with a key above every one locked, so they are locked after them.
        $run = $this->runsOf([$first])[$first];
        $reach = self::atMost($this->reach($event->id, $range, $run));
        $added = array_values(array_diff($reach, array_keys($locked), [$event->id]));
        $locked += $this->lockAll($added);
        $locked[$event->id] = $event;
        $held = $this->holdingAttendance($reach);
        $keys = array_values(array_diff($reach, $held));
        sort($keys);

        return [$run, array_map(static fn (int $key): Event => $locked[$key], $keys)];
    }

    /**
     * Whether an event is of a run: its run holds another event, or it keeps a recurrence itself, which one
     * that never ends may keep before any other event is made.
     *
     * @param  Event  $event  The event.
     * @param  array<int, array{canceled: bool, firstStart: ?\DateTimeImmutable}>  $run  Its run, by its events' row keys.
     */
    private static function isRun(Event $event, array $run): bool
    {
        return count($run) > 1 || ($event->first_of_run_event_id === null && $event->recurrence !== null);
    }

    /**
     * The events of a range, where they are no more than one range changes.
     *
     * @param  list<int>  $reach  The events' row keys.
     * @return list<int> The same keys.
     *
     * @throws EventRangeRefused With code `invalidArgument` naming `range` for more than {@see MOST_EVENTS} events.
     */
    private static function atMost(array $reach): array
    {
        if (count($reach) > self::MOST_EVENTS) {
            throw new EventRangeRefused(StandardRefusals::invalidArgument(['range' => 'That would change more than '.self::MOST_EVENTS.' events at once. Choose a later event and This and following events.']));
        }

        return $reach;
    }

    /**
     * Some events locked for a change, lower key first, in one statement.
     *
     * @param  list<int>  $keys  The events' row keys.
     * @return array<int, Event> By their row keys.
     */
    private function lockAll(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        return Event::query()->whereKey($keys)->orderBy('id')->lockForUpdate()->get()->keyBy('id')->all();
    }

    /**
     * The events of some runs, each with whether it is canceled and when its first meeting starts, in one
     * statement.
     *
     * @param  list<int>  $firsts  The row keys of the runs' first events.
     * @return array<int, array<int, array{canceled: bool, firstStart: ?\DateTimeImmutable}>> By the first events' keys, then by each event's.
     */
    private function runsOf(array $firsts): array
    {
        $rows = $this->connections->connection()->table('events')
            ->leftJoin('event_meetings', 'event_meetings.event_id', '=', 'events.id')
            ->where(static function (QueryBuilder $run) use ($firsts): void {
                $run->whereIn('events.id', $firsts)->orWhereIn('events.first_of_run_event_id', $firsts);
            })
            ->groupBy('events.id', 'events.first_of_run_event_id', 'events.canceled_at')
            ->selectRaw('events.id, events.first_of_run_event_id, events.canceled_at, min(event_meetings.starts_at) as first_start')
            ->get()->all();
        $runs = [];
        foreach ($rows as $row) {
            $key = (int) $row->id;
            $first = $row->first_of_run_event_id === null ? $key : (int) $row->first_of_run_event_id;
            $runs[$first][$key] = [
                'canceled' => $row->canceled_at !== null,
                'firstStart' => $row->first_start === null ? null : new \DateTimeImmutable((string) $row->first_start),
            ];
        }

        return $runs;
    }

    /**
     * The events a range of a run reaches, before attendance is asked: this and following events, or all
     * events, but those that have started or are canceled.
     *
     * @param  int  $named  The row key of the event named.
     * @param  EventRange  $range  This and following events, or all events.
     * @param  array<int, array{canceled: bool, firstStart: ?\DateTimeImmutable}>  $run  The run, by its events' row keys.
     * @return list<int> The events' row keys.
     */
    private function reach(int $named, EventRange $range, array $run): array
    {
        $now = $this->days->now();
        $from = $run[$named]['firstStart'] ?? null;
        $reach = [];
        foreach ($run as $key => $one) {
            $inRange = $range === EventRange::AllEvents || $key === $named || ($from !== null && $one['firstStart'] !== null && $one['firstStart'] > $from);
            $started = $one['firstStart'] !== null && $one['firstStart'] <= $now;
            if ($inRange && ! $started && ! $one['canceled']) {
                $reach[] = $key;
            }
        }

        return $reach;
    }

    /**
     * Of some events, those with a meeting that holds attendance, in a number of statements that does not grow
     * with them.
     *
     * @param  list<int>  $keys  The events' row keys.
     * @return list<int>
     */
    private function holdingAttendance(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $events = [];
        foreach (EventMeeting::query()->whereIn('event_id', $keys)->toBase()->get(['id', 'event_id'])->all() as $meeting) {
            $events[(int) $meeting->id] = (int) $meeting->event_id;
        }
        $held = [];
        foreach ($this->attendance->listWithAttendance(array_keys($events)) as $meeting) {
            $held[$events[$meeting]] = true;
        }

        return array_keys($held);
    }

    /**
     * End the run's recurrence where a cancel past the event named ends it, only where that is earlier than
     * the end it has.
     *
     * @param  Event  $event  The event named.
     * @param  EventRange  $range  This and following events, or all events.
     * @param  array<int, array{canceled: bool, firstStart: ?\DateTimeImmutable}>  $run  The run as it stood under the locks.
     */
    private function endRule(Event $event, EventRange $range, array $run): void
    {
        $first = Event::query()->whereKey($event->first_of_run_event_id ?? $event->id)->firstOrFail();
        if ($first->recurrence === null) {
            return;
        }
        $now = $this->days->now();
        $starts = array_values(array_filter(array_map(static fn (array $one): ?\DateTimeImmutable => $one['firstStart'], $run)));
        if ($range === EventRange::ThisAndFollowing) {
            $from = $run[$event->id]['firstStart'] ?? null;
            if ($from === null) {
                return;
            }
            $day = self::dayBefore($this->days->dayOf($from));
        } else {
            $coming = array_values(array_filter($starts, static fn (\DateTimeImmutable $start): bool => $start > $now));
            if ($coming !== []) {
                $day = self::dayBefore($this->days->dayOf(min($coming)));
            } elseif ($starts !== []) {
                $day = $this->days->dayOf(max($starts));
            } else {
                return;
            }
        }
        $recurrence = RecurrenceRule::fromText($first->recurrence);
        $ended = RecurrenceRule::endingOn($recurrence, $day);
        $last = RecurrenceRule::lastDay($recurrence);
        if ($last !== null && $ended->until !== null && $ended->until >= $last) {
            return;
        }
        $first->recurrence = RecurrenceRule::text($ended);
        $first->save();
    }

    /**
     * The run's recurrence started again where a move of the range moves its events to other days: the text
     * to keep, worked out before any event is moved, so a move its patterns cannot say changes nothing.
     *
     * As on a calendar, the rule from then on describes the events the choice moved: for this and following
     * events from the event named, for all events from the earliest event the range moves. It is the old
     * rule's pattern moved by the same days, started on that event's day moved, or, where that event was moved
     * by hand off the pattern, on the pattern's day nearest it moved; its count is the events of the run from
     * that event on that are not canceled. Where the rule starts after that event, as it does after a move of
     * this and following events, it starts again on its own first day moved and counts from that day. A move that changes only the time of day changes no day, and the
     * rule, which holds days, is kept as it is. Each event of the range on a day the old rule gave falls on a
     * day the new rule gives; where one would not, the patterns the organization offers cannot say the run as
     * moved, and the move is refused. An event moved by hand off the old rule is moved as the rest are and
     * stays off the rule, as it was.
     *
     * @param  Event  $event  The event named.
     * @param  array<int, array{canceled: bool, firstStart: ?\DateTimeImmutable}>  $run  The run as it stood under the locks, before the move.
     * @param  EventMeeting  $oldFirst  The event named's first meeting before the move.
     * @param  \DateTimeImmutable  $newStart  Its first meeting's start as sent.
     * @param  list<Event>  $reached  The events the range moves, the event named among them.
     * @return ?string The rule's text; null where the run keeps no rule or no event moves to another day.
     *
     * @throws EventRangeRefused With code `invalidArgument` naming `meetings` where the run as moved cannot be said.
     */
    private function movedRule(Event $event, array $run, EventMeeting $oldFirst, \DateTimeImmutable $newStart, array $reached): ?string
    {
        $days = $this->daysBetween($oldFirst->starts_at, $newStart);
        if ($days === 0) {
            return null;
        }
        $kept = Event::query()->whereKey($event->first_of_run_event_id ?? $event->id)->value('recurrence');
        if (! is_string($kept)) {
            return null;
        }
        $from = $oldFirst->starts_at->toDateTimeImmutable();
        foreach ($reached as $one) {
            $start = $run[$one->id]['firstStart'] ?? null;
            if ($start !== null && $start < $from) {
                $from = $start;
            }
        }
        $old = RecurrenceRule::fromText($kept);
        // Read through the run's last event, however long a run with no end has stood.
        $starts = array_values(array_filter(array_map(static fn (array $one): ?\DateTimeImmutable => $one['firstStart'], $run)));
        $lastDay = max($old->start->format('Y-m-d'), $this->days->dayOf($starts === [] ? $from : max($starts)));
        $oldDays = RecurrenceRule::occurrences($old, $lastDay);
        // Where the rule already starts after that event, as after a move of this and following events, it
        // starts again on its own first day moved, and counts the events from that day on.
        $ruleStart = $this->days->dayOf($from) < $oldDays[0] ? $oldDays[0] : null;
        $following = 0;
        foreach ($run as $one) {
            $at = $one['firstStart'];
            if ($one['canceled'] || $at === null) {
                continue;
            }
            if ($ruleStart === null ? $at >= $from : $this->days->dayOf($at) >= $ruleStart) {
                $following++;
            }
        }
        $slot = self::nearest($oldDays, $this->days->dayOf($from));
        $local = $this->days->local($newStart);
        $start = new \DateTimeImmutable(self::daysOn($slot, $days).' '.$local->format('H:i:s'), $local->getTimezone());
        $moved = RecurrenceRule::movedTo($old, $start, $days, $following);
        if ($moved instanceof Refusal) {
            throw new EventRangeRefused(self::ruleCannotFollow());
        }
        $onOld = array_flip($oldDays);
        $newDays = array_flip(RecurrenceRule::occurrences($moved, self::daysOn($lastDay, max($days, 0))));
        foreach ($reached as $one) {
            $first = $run[$one->id]['firstStart'] ?? null;
            $day = $first === null ? null : $this->days->dayOf($first);
            if ($day !== null && isset($onOld[$day]) && ! isset($newDays[self::daysOn($day, $days)])) {
                throw new EventRangeRefused(self::ruleCannotFollow());
            }
        }

        return RecurrenceRule::text($moved);
    }

    /**
     * Of some days, the one nearest a day, the earlier of two as near; the day itself where it is among them.
     *
     * @param  list<string>  $days  The days, `Y-m-d`, at least one.
     * @param  string  $day  The day, `Y-m-d`.
     * @return string The day, `Y-m-d`.
     */
    private static function nearest(array $days, string $day): string
    {
        $utc = new \DateTimeZone('UTC');
        $at = new \DateTimeImmutable($day, $utc);
        $nearest = $days[0];
        foreach ($days as $one) {
            $apart = abs((int) $at->diff(new \DateTimeImmutable($one, $utc))->format('%r%a'));
            if ($apart < abs((int) $at->diff(new \DateTimeImmutable($nearest, $utc))->format('%r%a'))) {
                $nearest = $one;
            }
        }

        return $nearest;
    }

    /**
     * The refusal of a move of a range named from an event the range leaves as it is, where one event's own
     * move would not be refused.
     */
    private static function namedLeft(): Refusal
    {
        return StandardRefusals::invalidArgument(['range' => 'You can\'t move other events from this one: it has started or has people checked in. Move it alone, or choose the next event and This and following events.']);
    }

    /**
     * The refusal of a move of a range to days the run's repeat cannot be said on.
     */
    private static function ruleCannotFollow(): Refusal
    {
        return StandardRefusals::invalidArgument(['meetings' => 'You can\'t move these events together to that day: their repeat can\'t be kept on it. Choose another day, or move this event alone.']);
    }

    /**
     * The spans wanted in each area with some meetings' added: each area a meeting names held for its part,
     * else for the meeting, with its end, or the start and the event's length where none is sent. A meeting
     * with neither, an area not on record and a part at fault are left out, since the event's own act
     * refuses them.
     *
     * @param  array<int, list<MeetingSpan>>  $wanted  The spans wanted so far, by the area's row key.
     * @param  list<MeetingInput>  $meetings  The meetings.
     * @param  ?int  $lengthSeconds  The event's length.
     * @param  int  $holder  The row key of the event that holds them.
     * @return array<int, list<MeetingSpan>>
     */
    private function withSpans(array $wanted, array $meetings, ?int $lengthSeconds, int $holder): array
    {
        foreach ($meetings as $meeting) {
            $end = $meeting->endsAt ?? self::endOf($meeting->startsAt, $lengthSeconds);
            if ($end === null || $end <= $meeting->startsAt) {
                continue;
            }
            foreach ($meeting->areas as $area) {
                $found = $this->areas->find($area->areaId);
                $start = $area->startsAt ?? $meeting->startsAt;
                $until = $area->endsAt ?? $end;
                if ($found === null || ($area->startsAt === null) !== ($area->endsAt === null) || $until <= $start) {
                    continue;
                }
                $wanted[$found->key][] = new MeetingSpan($start, $until, $holder);
            }
        }

        return $wanted;
    }

    /**
     * Where a meeting sent with no end ends: its start and the event's length.
     *
     * @param  \DateTimeImmutable  $start  Its start.
     * @param  ?int  $lengthSeconds  The event's length; null for none.
     * @return ?\DateTimeImmutable Null where the event has no length.
     */
    private static function endOf(\DateTimeImmutable $start, ?int $lengthSeconds): ?\DateTimeImmutable
    {
        return $lengthSeconds === null ? null : $start->add(new \DateInterval("PT{$lengthSeconds}S"));
    }

    /**
     * How many days lie from one moment's day to another's, on the organization's calendar.
     *
     * @param  \DateTimeInterface  $from  The first moment.
     * @param  \DateTimeInterface  $to  The second; earlier gives a negative count.
     */
    private function daysBetween(\DateTimeInterface $from, \DateTimeInterface $to): int
    {
        $utc = new \DateTimeZone('UTC');

        return (int) new \DateTimeImmutable($this->days->dayOf($from), $utc)->diff(new \DateTimeImmutable($this->days->dayOf($to), $utc))->format('%r%a');
    }

    /**
     * A day some days on from another.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  int  $days  How many days on; negative for earlier.
     * @return string The day, `Y-m-d`.
     */
    private static function daysOn(string $day, int $days): string
    {
        return new \DateTimeImmutable($day, new \DateTimeZone('UTC'))->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }

    /**
     * The day before a day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @return string The day before, `Y-m-d`.
     */
    private static function dayBefore(string $day): string
    {
        return new \DateTimeImmutable($day, new \DateTimeZone('UTC'))->modify('-1 day')->format('Y-m-d');
    }

    /**
     * The event named as it is stored after the change, given to the event the caller holds.
     *
     * @param  Event  $event  The event named.
     */
    private function asStored(Event $event): Event
    {
        $stored = Event::query()->whereKey($event->id)->firstOrFail();
        $event->setRawAttributes($stored->getAttributes(), true);

        return $event;
    }
}
