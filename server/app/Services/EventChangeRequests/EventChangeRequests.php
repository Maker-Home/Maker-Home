<?php

declare(strict_types=1);

namespace App\Services\EventChangeRequests;

use App\Contracts\Events\AreaRepository;
use App\Contracts\Events\Teaching;
use App\Contracts\RateLimits\MadeLimit;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\EventChangeRequests\EventChangeRequestState;
use App\Enums\EventChangeRequests\EventChangeRequestType;
use App\Enums\Events\EventPlaceType;
use App\Jobs\EventChangeRequests\SendClassChangedByInstructorNotice;
use App\Jobs\EventChangeRequests\SendEventChangeRequestNotice;
use App\Models\EventChangeRequests\EventChangeRequest;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Services\Events\ClassScheduling;
use App\Services\Events\EventDays;
use App\Services\Events\EventRepository;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\EventChangeRequests\EventChangeRequestAsk;
use App\Support\EventChangeRequests\RefusedChange;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\EventSchedule;
use App\Support\Events\MeetingArea;
use App\Support\Events\MeetingAreaInput;
use App\Support\Events\MeetingInput;
use App\Support\Events\MeetingSpan;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;

/**
 * Requests to move or cancel a class (docs/design.md EVT-11): the one place a request is made, withdrawn,
 * approved and declined. An instructor asks, saying what is wanted and why; one request of a class waits
 * at a time. While nobody is signed up for the class, the instructor's move or cancel is made at once and
 * no admin decides it, unless it would remove or change a meeting that has started, or cancel a class with
 * one; each made at once counts toward the classes the person schedules in a day. Otherwise an admin approves it, and the move or the cancel is then made by the same code an admin's own
 * move or cancel runs ({@see EventRepository}), with everyone registered told and refunds where owed, in the one
 * transaction that marks the request approved; or declines it with words of their own. The instructor is
 * told either way. Each act runs with the class locked first and then the request, the order a move or a
 * cancel of the class takes, so a request decided twice at once is decided once.
 *
 * A move asked is bounded as an instructor's own scheduling is ({@see ClassScheduling::outOfBounds()}),
 * and is kept as it would be made: each meeting with its end, one left out worked out when it is asked
 * from the class's length as it is then, so a later change of the length changes nothing of a request
 * that waits, and what is approved is what was asked.
 */
final readonly class EventChangeRequests
{
    /** How a moment is kept in a request's meetings. */
    private const string MOMENT = 'Y-m-d\TH:i:s.u\Z';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  EventRepository  $repository  Checks a move, and makes the move or the cancel once approved.
     * @param  AreaRepository  $areas  The area a move names.
     * @param  ClassScheduling  $scheduling  The bounds of what an instructor schedules.
     * @param  Teaching  $teaching  Whether the person who asks teaches the class, asked again under its lock.
     * @param  EventDays  $days  The moment now.
     * @param  ClassSignUps  $signUps  Whether anybody is signed up for the class, asked under its lock.
     * @param  Dispatcher  $jobs  Pushes the notices.
     * @param  LoggerInterface  $log  The log.
     * @param  MadeLimit  $made  Asks and counts each change made at once against the classes the person schedules in a day.
     * @param  KeyColumns  $keyColumns  Writes who decided it, the integration key's column once it is there.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private EventRepository $repository,
        private AreaRepository $areas,
        private ClassScheduling $scheduling,
        private Teaching $teaching,
        private EventDays $days,
        private ClassSignUps $signUps,
        private Dispatcher $jobs,
        private LoggerInterface $log,
        private MadeLimit $made,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Ask for a class to be moved or canceled, with the class locked. While nobody is signed up for it
     * ({@see ClassSignUps}), the change is made at once, in the same transaction, by the code an approval
     * runs, so every rule of a move or a cancel holds as it does there: the request is kept as made and
     * approved in one moment with nobody who decided it, a request of the class that was waiting is
     * withdrawn as any change of the class withdraws it, the events role is told, and the change counts
     * toward the classes the person schedules in a day. Once somebody is signed up, and where a move would
     * remove a meeting that has started, or change its start, its end, its areas or their parts, or a cancel is asked of a class with a meeting that has started, the request waits for
     * an admin, and a reason is needed.
     *
     * @param  Event  $event  The class, which the person teaches.
     * @param  Person  $by  Who asks.
     * @param  EventChangeRequestAsk  $ask  What they ask, and why.
     * @param  ?\Closure(): bool  $readsEveryEvent  Whether the person may read every event, asked only of a double booking with an event they may not otherwise read, whose title is then named; null to name every event.
     * @return EventChangeRequest|Refusal|RefusalResponse A refusal: `permissionMissing` at the records for a
     *                                                    person who no longer teaches it, as the permission
     *                                                    step answers one, which the operation marks;
     *                                                    `changeRequestPending`, carrying the request
     *                                                    waiting, while somebody is signed up; `eventCanceled`;
     *                                                    `eventEnded` for a class that is over; `invalidArgument` for
     *                                                    a move that changes nothing, meetings at fault or past
     *                                                    what an instructor schedules, and naming `reason` for
     *                                                    none given where one is needed; `unknownReference`
     *                                                    naming a meeting's `areaId` or a meeting the class
     *                                                    does not have;
     *                                                    for a change made at once, any refusal of making it,
     *                                                    `areaClash` among them, and the limiter's `overLimit`
     *                                                    with `Retry-After` for a person past the classes they
     *                                                    schedule in a day. A request that waits is never
     *                                                    refused for that number.
     */
    public function request(Event $event, Person $by, EventChangeRequestAsk $ask, ?\Closure $readsEveryEvent = null): EventChangeRequest|Refusal|RefusalResponse
    {
        try {
            return $this->connections->connection()->transaction(function () use ($event, $by, $ask, $readsEveryEvent): EventChangeRequest|Refusal|RefusalResponse {
                $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
                // Asked again under the lock, so a person taken off the class meanwhile asks nothing.
                if (! $this->teaching->isEventInstructor($by->id, $locked->id)) {
                    return StandardRefusals::recordRefused(Permission::EventsEventChangeRequestMineCreate);
                }
                // Asked under the lock that signing up takes, so nobody signs up between this and the change.
                $atOnce = ! $this->signUps->any($locked->id);
                if (! $atOnce) {
                    $waits = $this->refusalOfWaiting($locked, $ask, 'Somebody is signed up for this class, so an admin decides: say why, for the admin.');
                    if ($waits !== null) {
                        return $waits;
                    }
                }
                if ($locked->canceled_at !== null) {
                    return EventRepository::canceled();
                }
                $meetings = $this->repository->meetingsOf([$locked])[$locked->id] ?? [];
                $spans = [];
                $schedule = null;
                $asked = $ask->meetings ?? [];
                if ($ask->type === EventChangeRequestType::Move) {
                    $bounded = $this->outOfBounds($locked, $asked);
                    if ($bounded !== null) {
                        return $bounded;
                    }
                    $schedule = $this->askedSchedule($locked, $asked, $ask->reason);
                    if ($schedule instanceof Refusal) {
                        return $schedule;
                    }
                    $would = $this->repository->wouldSchedule($locked, $schedule);
                    if ($would instanceof Refusal) {
                        return $would;
                    }
                    [$changes, $spans] = $would;
                    if (! $changes) {
                        return StandardRefusals::invalidArgument(['meetings' => 'The class meets at these times and in these areas already.'], 'The move asked changes neither the meetings nor their areas.');
                    }
                    if ($atOnce && $this->touchesStarted($meetings, $this->repository->meetingAreasOf([$locked]), $asked, $spans)) {
                        $atOnce = false;
                        $waits = $this->refusalOfWaiting($locked, $ask, 'A meeting of this class has started, so an admin decides: say why, for the admin.');
                        if ($waits !== null) {
                            return $waits;
                        }
                    }
                } elseif ($this->repository->isOver($meetings)) {
                    return EventRepository::ended();
                } elseif ($atOnce && $this->repository->hasStarted($meetings)) {
                    $atOnce = false;
                    $waits = $this->refusalOfWaiting($locked, $ask, 'A meeting of this class has started, so an admin decides: say why, for the admin.');
                    if ($waits !== null) {
                        return $waits;
                    }
                } elseif ($atOnce && $ask->reason === null) {
                    return StandardRefusals::invalidArgument(['reason' => 'Say why the class is canceled: people read it on the calendar.'], 'A cancel gives a reason, as an admin\'s own does.');
                }
                if ($atOnce) {
                    $over = $this->made->checkMade(RateLimitClass::ClassScheduling, $by->publicId());
                    if ($over !== null) {
                        return $over;
                    }
                }
                $request = new EventChangeRequest([
                    'event_id' => $locked->id,
                    'requested_by_person_id' => $by->id,
                    'type' => $ask->type,
                    'meetings' => $ask->type === EventChangeRequestType::Move ? array_map(static fn (MeetingInput $meeting, int $index): array => [
                        'meetingId' => $meeting->id,
                        'startsAt' => CarbonImmutable::instance($meeting->startsAt)->utc()->format(self::MOMENT),
                        'endsAt' => CarbonImmutable::instance(($spans[$index] ?? throw new \LogicException('Every meeting asked is given its end.'))->end)->utc()->format(self::MOMENT),
                        'areas' => array_map(static fn (MeetingAreaInput $area): array => [
                            'areaId' => $area->areaId,
                            'startsAt' => $area->startsAt === null ? null : CarbonImmutable::instance($area->startsAt)->utc()->format(self::MOMENT),
                            'endsAt' => $area->endsAt === null ? null : CarbonImmutable::instance($area->endsAt)->utc()->format(self::MOMENT),
                        ], $meeting->areas),
                    ], $asked, array_keys($asked)) : null,
                    'reason' => $ask->reason,
                    'state' => $atOnce ? EventChangeRequestState::Approved : EventChangeRequestState::Pending,
                    ...$this->keyColumns->columns(ActedBy::system(), 'event_change_requests', 'decided'),
                    // Made and decided in one moment, by no admin.
                    'decided_at' => $atOnce ? CarbonImmutable::instance($this->days->now()) : null,
                    'decline_reason' => null,
                ]);
                $request->save();
                if (! $atOnce) {
                    $this->log->info('A change to a class was asked for', ['eventChangeRequestId' => $request->public_id, 'eventId' => $locked->public_id, 'type' => $ask->type->value]);

                    return $request;
                }
                $made = $this->make($request, $locked, $schedule, $ask->reason, $ask->allowDoubleBooking, $readsEveryEvent);
                if ($made instanceof Refusal) {
                    throw new RefusedChange($made);
                }
                // Counted with the classes the person schedules, once made: a refused try costs nothing.
                $this->made->countMade(RateLimitClass::ClassScheduling, $by->publicId());
                $this->jobs->dispatch(new SendClassChangedByInstructorNotice($request->public_id));
                $this->log->info('A class was changed by its instructor, nobody being signed up for it', ['eventChangeRequestId' => $request->public_id, 'eventId' => $locked->public_id, 'type' => $ask->type->value]);

                return $request;
            });
        } catch (RefusedChange $refused) {
            return $refused->refusal;
        } catch (UniqueConstraintViolationException) {
            $pending = EventChangeRequest::query()->where('event_id', $event->id)->where('state', EventChangeRequestState::Pending->value)->first();

            return $pending === null ? throw new \LogicException('A request was refused as a second pending one, and none is pending.') : self::pending($pending);
        }
    }

    /**
     * Withdraw a request, by the person who asked, while it waits.
     *
     * @param  EventChangeRequest  $request  The request.
     * @param  Person  $by  Who withdraws it.
     * @return EventChangeRequest|Refusal A refusal: `changeRequestDecided`.
     *
     * @throws \LogicException For a person who did not ask it, whom the operation refuses first.
     */
    public function withdraw(EventChangeRequest $request, Person $by): EventChangeRequest|Refusal
    {
        if ($request->requested_by_person_id !== $by->id) {
            throw new \LogicException('Only the person who asked a request withdraws it: the operation refuses anyone else first.');
        }

        return $this->connections->connection()->transaction(function () use ($request, $by): EventChangeRequest|Refusal {
            $locked = $this->lock($request);
            if ($locked->state !== EventChangeRequestState::Pending) {
                return self::decided();
            }
            $this->decide($locked, EventChangeRequestState::Withdrawn, ActedBy::person($by), null);

            return $locked;
        });
    }

    /**
     * Approve a request: in one transaction it is marked approved and the move or the cancel is made as an
     * admin's own is, so everyone registered is told and refunds are made where owed. A move whose area is
     * held then is refused, with nothing changed, until a double booking is allowed. The move or the cancel
     * carries the admin's words to everyone registered, or the request's own where the admin gives none;
     * the request keeps the instructor's words as they were. The instructor is told once the transaction
     * commits. A refusal of the change keeps its code and its words and names no field, since what it
     * would name is the request's and not the approval's.
     *
     * @param  EventChangeRequest  $request  The request.
     * @param  ActedBy  $by  The admin who approves it, or the integration key.
     * @param  bool  $allowDoubleBooking  Whether a move to a time its area is held is made all the same.
     * @param  ?string  $reason  What the move or the cancel tells everyone registered; null for the request's own.
     * @return EventChangeRequest|Refusal A refusal: `changeRequestDecided`; for a move, any refusal of
     *                                    giving the class its meetings, `areaClash` among them; for a
     *                                    cancel, `eventEnded`.
     */
    public function approve(EventChangeRequest $request, ActedBy $by, bool $allowDoubleBooking, ?string $reason = null): EventChangeRequest|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($request, $by, $allowDoubleBooking, $reason): EventChangeRequest|Refusal {
                $locked = $this->lock($request);
                if ($locked->state !== EventChangeRequestState::Pending) {
                    return self::decided();
                }
                // Marked first, so the move or the cancel made below does not withdraw it as moot.
                $this->decide($locked, EventChangeRequestState::Approved, $by, null);
                $event = Event::query()->whereKey($locked->event_id)->firstOrFail();
                $schedule = $locked->type === EventChangeRequestType::Move ? $this->scheduleOf($locked, $event, $reason) : null;
                $made = $schedule instanceof Refusal ? $schedule : $this->make($locked, $event, $schedule, $reason ?? $locked->reason, $allowDoubleBooking);
                if ($made instanceof Refusal) {
                    throw new RefusedChange(new Refusal($made->code, $made->message, $made->devMessage));
                }
                $this->jobs->dispatch(new SendEventChangeRequestNotice(EventChangeRequestNotices::APPROVED, $locked->public_id));
                $this->log->info('A change to a class was approved', ['eventChangeRequestId' => $locked->public_id, 'type' => $locked->type->value]);

                return $locked;
            });
        } catch (RefusedChange $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Decline a request, with words the instructor is told. Nothing of the class changes.
     *
     * @param  EventChangeRequest  $request  The request.
     * @param  ActedBy  $by  The admin who declines it, or the integration key.
     * @param  string  $reason  Why, as the instructor reads it.
     * @return EventChangeRequest|Refusal A refusal with code `changeRequestDecided`.
     */
    public function decline(EventChangeRequest $request, ActedBy $by, string $reason): EventChangeRequest|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($request, $by, $reason): EventChangeRequest|Refusal {
            $locked = $this->lock($request);
            if ($locked->state !== EventChangeRequestState::Pending) {
                return self::decided();
            }
            $this->decide($locked, EventChangeRequestState::Declined, $by, $reason);
            $this->jobs->dispatch(new SendEventChangeRequestNotice(EventChangeRequestNotices::DECLINED, $locked->public_id));

            return $locked;
        });
    }

    /**
     * The times and place a move asks, whole, as giving the class its meetings takes them: every meeting
     * asked, each with its areas.
     *
     * @param  EventChangeRequest  $request  A request to move the class.
     * @param  Event  $event  The class.
     * @param  ?string  $reason  What the move tells everyone registered; null for the request's own.
     * @return EventSchedule|Refusal A refusal with code `invalidArgument` naming `meetings` for a class with no
     *                               place yet whose meetings asked name no area.
     */
    public function scheduleOf(EventChangeRequest $request, Event $event, ?string $reason = null): EventSchedule|Refusal
    {
        $moment = static fn (?string $value): ?\DateTimeImmutable => $value === null ? null : CarbonImmutable::parse($value)->utc()->toDateTimeImmutable();
        $meetings = array_map(static fn (array $meeting): MeetingInput => new MeetingInput(
            $meeting['meetingId'],
            CarbonImmutable::parse($meeting['startsAt'])->utc()->toDateTimeImmutable(),
            $moment($meeting['endsAt']),
            array_map(static fn (array $area): MeetingAreaInput => new MeetingAreaInput($area['areaId'], $moment($area['startsAt']), $moment($area['endsAt'])), $meeting['areas']),
        ), $request->meetings ?? []);

        return $this->askedSchedule($event, $meetings, $reason ?? $request->reason);
    }

    /**
     * Make the move or the cancel a request asks, as an admin's own is made: the one function an approval
     * and a change made at once both run, in the transaction that marked the request approved, which is
     * marked first so the change does not withdraw it as moot.
     *
     * @param  EventChangeRequest  $request  The request, approved.
     * @param  Event  $event  The class.
     * @param  ?EventSchedule  $schedule  For a move, the times and place it asks, whole; null for a cancel.
     * @param  ?string  $reason  What the move or the cancel tells everyone registered and the calendar; null for none.
     * @param  bool  $allowDoubleBooking  Whether a move to a time its area is held is made all the same.
     * @param  ?\Closure(): bool  $readsEveryEvent  Whether the person may read every event, for the words of a double booking; null to name every event.
     * @return Event|Refusal A refusal: for a move, any refusal of giving the class its meetings, `areaClash`
     *                       among them; for a cancel, `eventEnded`.
     *
     * @throws \LogicException For a move given no times and place, or a cancel given no reason.
     */
    private function make(EventChangeRequest $request, Event $event, ?EventSchedule $schedule, ?string $reason, bool $allowDoubleBooking, ?\Closure $readsEveryEvent = null): Event|Refusal
    {
        if ($request->type === EventChangeRequestType::Move) {
            return $this->repository->schedule($event, $schedule ?? throw new \LogicException('A move is made with its times and place.'), $allowDoubleBooking, $readsEveryEvent);
        }

        return $this->repository->cancel($event, $reason ?? throw new \LogicException('A cancel is made with a reason.'));
    }

    /**
     * Why a request that waits for an admin cannot be kept: no reason given, or one of the class waiting
     * already; null where it can.
     *
     * @param  Event  $event  The class, locked.
     * @param  EventChangeRequestAsk  $ask  What is asked.
     * @param  string  $why  The words that say why an admin decides, for a reason left out.
     */
    private function refusalOfWaiting(Event $event, EventChangeRequestAsk $ask, string $why): ?Refusal
    {
        if ($ask->reason === null) {
            return StandardRefusals::invalidArgument(['reason' => $why], 'A request that waits for an admin gives a reason.');
        }
        $pending = EventChangeRequest::query()->where('event_id', $event->id)->where('state', EventChangeRequestState::Pending->value)->first();

        return $pending === null ? null : self::pending($pending);
    }

    /**
     * Whether a move would remove a meeting that has started, or change its start, its end, its areas or
     * their parts (EVT-11): such a move waits for an admin, as it does once somebody is signed up.
     *
     * @param  list<EventMeeting>  $meetings  The class's meetings as they stand.
     * @param  array<int, list<MeetingArea>>  $areas  The areas each of them names, by the meeting's row key.
     * @param  list<MeetingInput>  $asked  The meetings asked, in the order sent.
     * @param  array<int, MeetingSpan>  $spans  Each asked meeting's span, its end worked out, by its index in the order sent.
     */
    private function touchesStarted(array $meetings, array $areas, array $asked, array $spans): bool
    {
        $now = $this->days->now();
        foreach ($meetings as $meeting) {
            if ($meeting->starts_at > $now) {
                continue;
            }
            $index = null;
            foreach ($asked as $at => $one) {
                if ($one->id === $meeting->public_id) {
                    $index = $at;
                }
            }
            $span = $index === null ? null : ($spans[$index] ?? null);
            if ($index === null || $span === null || ! $meeting->starts_at->equalTo(CarbonImmutable::instance($span->start)) || ! $meeting->ends_at->equalTo(CarbonImmutable::instance($span->end))) {
                return true;
            }
            $held = $areas[$meeting->id] ?? [];
            if (count($held) !== count($asked[$index]->areas)) {
                return true;
            }
            foreach ($asked[$index]->areas as $position => $area) {
                $found = $this->areas->find($area->areaId);
                if ($found === null || ! $held[$position]->sameAs(new MeetingArea($found->key, $area->startsAt, $area->endsAt))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The refusal of meetings asked past what an instructor schedules; null where they are within it. A
     * meeting the class has, sent at its own start, is not asked to start later than now, so a class under
     * way can still be moved from its next meeting on.
     *
     * @param  Event  $event  The class, locked.
     * @param  list<MeetingInput>  $meetings  The meetings asked, in the order sent.
     */
    private function outOfBounds(Event $event, array $meetings): ?Refusal
    {
        $starts = [];
        foreach ($this->repository->meetingsOf([$event])[$event->id] ?? [] as $meeting) {
            $starts[$meeting->public_id] = $meeting->starts_at;
        }
        $kept = [];
        foreach ($meetings as $index => $meeting) {
            if ($meeting->id !== null && isset($starts[$meeting->id]) && $starts[$meeting->id]->equalTo(CarbonImmutable::instance($meeting->startsAt))) {
                $kept[] = $index;
            }
        }

        return $this->scheduling->outOfBounds($event->course_id, $meetings, $kept);
    }

    /**
     * A move's times and place, whole: every meeting asked, each with its areas; the place is in areas where
     * a meeting names one, and the class's own place where none does.
     *
     * @param  Event  $event  The class.
     * @param  list<MeetingInput>  $meetings  The meetings asked.
     * @param  ?string  $reason  Why; null for none given.
     * @return EventSchedule|Refusal A refusal with code `invalidArgument` naming `meetings` for a class with no
     *                               place yet whose meetings asked name no area.
     */
    private function askedSchedule(Event $event, array $meetings, ?string $reason): EventSchedule|Refusal
    {
        foreach ($meetings as $meeting) {
            if ($meeting->areas !== []) {
                return new EventSchedule($meetings, new EventPlaceInput(EventPlaceType::Area), $reason);
            }
        }
        $stored = EventRepository::storedPlace($event);
        if ($stored === null) {
            return StandardRefusals::invalidArgument(['meetings' => 'Name the areas: the class has no place yet.'], 'A move of a class with no place names its areas.');
        }

        return new EventSchedule($meetings, new EventPlaceInput($stored->type, onlineLink: $stored->onlineLink, words: $stored->words), $reason);
    }

    /**
     * A request read again under a lock, its class locked first, the order a move or a cancel takes.
     *
     * @param  EventChangeRequest  $request  The request.
     */
    private function lock(EventChangeRequest $request): EventChangeRequest
    {
        Event::query()->whereKey($request->event_id)->lockForUpdate()->firstOrFail();

        return EventChangeRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Mark a request decided, through the audit path.
     *
     * @param  EventChangeRequest  $request  The request, locked.
     * @param  EventChangeRequestState  $state  How it was decided.
     * @param  ActedBy  $by  Who decided it: a person, or an integration key; never the system, which
     *                       decides nothing here, so a request decided here is never read as made at once.
     * @param  ?string  $declineReason  An admin's words, for one declined; null for any other.
     */
    private function decide(EventChangeRequest $request, EventChangeRequestState $state, ActedBy $by, ?string $declineReason): void
    {
        $request->state = $state;
        $request->fill($this->keyColumns->columns($by, 'event_change_requests', 'decided'));
        $request->decided_at = CarbonImmutable::instance($this->days->now());
        $request->decline_reason = $declineReason;
        $request->save();
    }

    /**
     * The refusal of a second request while one waits, carrying the one waiting.
     *
     * @param  EventChangeRequest  $pending  The request waiting.
     */
    private static function pending(EventChangeRequest $pending): Refusal
    {
        return self::pendingRefusal($pending->public_id, $pending->type);
    }

    /**
     * The refusal of a second request while one waits, carrying the one waiting by its id and type: the one
     * sentence, which the practice class answers too (docs/design.md EVT-48).
     *
     * @param  string  $id  The id of the request waiting.
     * @param  EventChangeRequestType  $type  What it asks.
     */
    public static function pendingRefusal(string $id, EventChangeRequestType $type): Refusal
    {
        return new Refusal(RefusalCode::ChangeRequestPending, 'This class has a request waiting for an admin already. Withdraw it first, or wait for the answer.', 'One request of a class waits at a time.', changeRequest: ['id' => $id, 'type' => $type->value]);
    }

    /**
     * The refusal of a request that is no longer waiting.
     */
    private static function decided(): Refusal
    {
        return new Refusal(RefusalCode::ChangeRequestDecided, 'This request was decided or withdrawn already.', 'The request is not pending.');
    }
}
