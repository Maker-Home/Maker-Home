<?php

declare(strict_types=1);

namespace App\Services\EventChangeRequests;

use App\Contracts\EventGround\AreaBook;
use App\Contracts\Events\Teaching;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\EventChangeRequests\EventChangeRequestState;
use App\Enums\EventChangeRequests\EventChangeRequestType;
use App\Enums\Events\EventPlaceType;
use App\Jobs\EventChangeRequests\SendEventChangeRequestNotice;
use App\Models\EventChangeRequests\EventChangeRequest;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Services\Events\ClassScheduling;
use App\Services\Events\EventBook;
use App\Services\Events\EventDays;
use App\Support\Api\StandardRefusals;
use App\Support\EventChangeRequests\EventChangeRequestAsk;
use App\Support\EventChangeRequests\RefusedChange;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\EventSchedule;
use App\Support\Events\MeetingInput;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;

/**
 * Requests to move or cancel a class (docs/design.md EVT-11): the one place a request is made, withdrawn,
 * approved and declined. An instructor asks, saying what is wanted and why; one request of a class waits
 * at a time. An admin approves it, and the move or the cancel is then made by the same code an admin's own
 * move or cancel runs ({@see EventBook}), with everyone registered told and refunds where owed, in the one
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
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  EventBook  $book  Checks a move, and makes the move or the cancel once approved.
     * @param  AreaBook  $areas  The area a move names.
     * @param  ClassScheduling  $scheduling  The bounds of what an instructor schedules.
     * @param  Teaching  $teaching  Whether the person who asks teaches the class, asked again under its lock.
     * @param  EventDays  $days  The moment now.
     * @param  Dispatcher  $jobs  Pushes the notices.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionInterface $database,
        private EventBook $book,
        private AreaBook $areas,
        private ClassScheduling $scheduling,
        private Teaching $teaching,
        private EventDays $days,
        private Dispatcher $jobs,
        private LoggerInterface $log,
    ) {}

    /**
     * Ask for a class to be moved or canceled, with the class locked.
     *
     * @param  Event  $event  The class, which the person teaches.
     * @param  Person  $by  Who asks.
     * @param  EventChangeRequestAsk  $ask  What they ask, and why.
     * @return EventChangeRequest|Refusal A refusal: `notFound` for a person who no longer teaches it, as
     *                                    the permission step answers one; `changeRequestPending`,
     *                                    carrying the request waiting; `eventCanceled`; `eventEnded` for
     *                                    a class that is over; `malformed` for a move that changes nothing,
     *                                    meetings at fault or past what an instructor schedules;
     *                                    `unknownReference` naming `areaId` or a meeting the class does
     *                                    not have.
     */
    public function request(Event $event, Person $by, EventChangeRequestAsk $ask): EventChangeRequest|Refusal
    {
        try {
            return $this->database->transaction(function () use ($event, $by, $ask): EventChangeRequest|Refusal {
                $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
                // Asked again under the lock, so a person taken off the class meanwhile asks nothing.
                if (! $this->teaching->teachesEvent($by->id, $locked->id)) {
                    return StandardRefusals::notFound();
                }
                $pending = EventChangeRequest::query()->where('event_id', $locked->id)->where('state', EventChangeRequestState::Pending->value)->first();
                if ($pending !== null) {
                    return self::pending($pending);
                }
                if ($locked->canceled_at !== null) {
                    return EventBook::canceled();
                }
                $areaKey = null;
                $spans = [];
                if ($ask->type === EventChangeRequestType::Move) {
                    $area = $ask->areaId === null ? null : $this->areas->find($ask->areaId);
                    if ($ask->areaId !== null && $area === null) {
                        return EventBook::unknown('areaId', 'No area that is not retired has that id.');
                    }
                    $areaKey = $area?->key;
                    $bounded = $ask->meetings === null ? null : $this->outOfBounds($locked, $ask->meetings);
                    if ($bounded !== null) {
                        return $bounded;
                    }
                    $schedule = $this->askedSchedule($locked, $ask->meetings, $ask->areaId, $ask->reason);
                    if ($schedule instanceof Refusal) {
                        return $schedule;
                    }
                    $would = $this->book->wouldSchedule($locked, $schedule);
                    if ($would instanceof Refusal) {
                        return self::asAsked($would);
                    }
                    [$changes, $spans] = $would;
                    if (! $changes) {
                        return StandardRefusals::malformed([($ask->meetings === null ? 'areaId' : 'meetings') => 'The class meets at these times and in this place already.'], 'The move asked changes neither the meetings nor the place.');
                    }
                } elseif ($this->book->isOver($this->book->meetingsOf([$locked])[$locked->id] ?? [])) {
                    return EventBook::ended();
                }
                $request = new EventChangeRequest([
                    'event_id' => $locked->id,
                    'requested_by_person_id' => $by->id,
                    'type' => $ask->type,
                    'meetings' => $ask->meetings === null ? null : array_map(static fn (MeetingInput $meeting, int $index): array => [
                        'meetingId' => $meeting->id,
                        'startsAt' => CarbonImmutable::instance($meeting->startsAt)->utc()->format(self::MOMENT),
                        'endsAt' => CarbonImmutable::instance(($spans[$index] ?? throw new \LogicException('Every meeting asked is given its end.'))->end)->utc()->format(self::MOMENT),
                    ], $ask->meetings, array_keys($ask->meetings)),
                    'area_id' => $areaKey,
                    'reason' => $ask->reason,
                    'state' => EventChangeRequestState::Pending,
                    'decided_by_person_id' => null,
                    'decided_at' => null,
                    'decline_reason' => null,
                ]);
                $request->save();
                $this->log->info('A change to a class was asked for', ['eventChangeRequestId' => $request->public_id, 'eventId' => $locked->public_id, 'type' => $ask->type->value]);

                return $request;
            });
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
     * @return EventChangeRequest|Refusal A refusal: `notFound` for a request someone else asked, exactly
     *                                    as one that is not there; `changeRequestDecided`.
     */
    public function withdraw(EventChangeRequest $request, Person $by): EventChangeRequest|Refusal
    {
        if ($request->requested_by_person_id !== $by->id) {
            return StandardRefusals::notFound();
        }

        return $this->database->transaction(function () use ($request, $by): EventChangeRequest|Refusal {
            $locked = $this->lock($request);
            if ($locked->state !== EventChangeRequestState::Pending) {
                return self::decided();
            }
            $this->decide($locked, EventChangeRequestState::Withdrawn, $by, null);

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
     * @param  Person  $by  The admin who approves it.
     * @param  bool  $allowDoubleBooking  Whether a move to a time its area is held is made all the same.
     * @param  ?string  $reason  What the move or the cancel tells everyone registered; null for the request's own.
     * @return EventChangeRequest|Refusal A refusal: `changeRequestDecided`; for a move, any refusal of
     *                                    giving the class its meetings, `areaClash` among them; for a
     *                                    cancel, `eventEnded`.
     */
    public function approve(EventChangeRequest $request, Person $by, bool $allowDoubleBooking, ?string $reason = null): EventChangeRequest|Refusal
    {
        try {
            return $this->database->transaction(function () use ($request, $by, $allowDoubleBooking, $reason): EventChangeRequest|Refusal {
                $locked = $this->lock($request);
                if ($locked->state !== EventChangeRequestState::Pending) {
                    return self::decided();
                }
                // Marked first, so the move or the cancel made below does not withdraw it as moot.
                $this->decide($locked, EventChangeRequestState::Approved, $by, null);
                $event = Event::query()->whereKey($locked->event_id)->firstOrFail();
                if ($locked->type === EventChangeRequestType::Move) {
                    $schedule = $this->scheduleOf($locked, $event, $reason);
                    $made = $schedule instanceof Refusal ? $schedule : $this->book->schedule($event, $schedule, $allowDoubleBooking);
                } else {
                    $made = $this->book->cancel($event, $reason ?? $locked->reason);
                }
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
     * @param  Person  $by  The admin who declines it.
     * @param  string  $reason  Why, as the instructor reads it.
     * @return EventChangeRequest|Refusal A refusal with code `changeRequestDecided`.
     */
    public function decline(EventChangeRequest $request, Person $by, string $reason): EventChangeRequest|Refusal
    {
        return $this->database->transaction(function () use ($request, $by, $reason): EventChangeRequest|Refusal {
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
     * The times and place a move asks, whole, as giving the class its meetings takes them: the meetings
     * asked, or the class's own where none were; the area asked, or the class's own place where none was.
     *
     * @param  EventChangeRequest  $request  A request to move the class.
     * @param  Event  $event  The class.
     * @param  ?string  $reason  What the move tells everyone registered; null for the request's own.
     * @return EventSchedule|Refusal A refusal with code `malformed` naming `areaId` for a class with no
     *                               place yet and no area asked.
     */
    public function scheduleOf(EventChangeRequest $request, Event $event, ?string $reason = null): EventSchedule|Refusal
    {
        $meetings = $request->meetings === null ? null : array_map(static fn (array $meeting): MeetingInput => new MeetingInput(
            $meeting['meetingId'],
            CarbonImmutable::parse($meeting['startsAt'])->utc()->toDateTimeImmutable(),
            $meeting['endsAt'] === null ? null : CarbonImmutable::parse($meeting['endsAt'])->utc()->toDateTimeImmutable(),
        ), $request->meetings);
        $area = $request->area_id === null ? null : ($this->areas->byKeys([$request->area_id])[$request->area_id] ?? null);

        return $this->askedSchedule($event, $meetings, $area?->id, $reason ?? $request->reason);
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
        foreach ($this->book->meetingsOf([$event])[$event->id] ?? [] as $meeting) {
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
     * A move's times and place, whole: those asked, and the class's own for what was not.
     *
     * @param  Event  $event  The class.
     * @param  ?list<MeetingInput>  $meetings  The meetings asked; null for the class's own.
     * @param  ?string  $areaId  The public id of the area asked; null for the class's own place.
     * @param  string  $reason  Why.
     * @return EventSchedule|Refusal A refusal with code `malformed` naming `areaId` for a class with no
     *                               place yet and no area asked.
     */
    private function askedSchedule(Event $event, ?array $meetings, ?string $areaId, string $reason): EventSchedule|Refusal
    {
        if ($meetings === null) {
            $meetings = array_map(static fn (EventMeeting $meeting): MeetingInput => new MeetingInput($meeting->public_id, $meeting->starts_at->toDateTimeImmutable(), $meeting->ends_at->toDateTimeImmutable()), $this->book->meetingsOf([$event])[$event->id] ?? []);
        }
        if ($areaId !== null) {
            return new EventSchedule($meetings, new EventPlaceInput(EventPlaceType::Area, areaId: $areaId), $reason);
        }
        $stored = EventBook::storedPlace($event);
        if ($stored === null) {
            return StandardRefusals::malformed(['areaId' => 'Name the area: the class has no place yet.'], 'A move of a class with no place names its area.');
        }
        $storedArea = $stored->areaKey === null ? null : ($this->areas->byKeys([$stored->areaKey])[$stored->areaKey] ?? null);

        return new EventSchedule($meetings, new EventPlaceInput($stored->type, areaId: $storedArea?->id, onlineLink: $stored->onlineLink, words: $stored->words), $reason);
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
     * @param  Person  $by  Who decided it.
     * @param  ?string  $declineReason  An admin's words, for one declined; null for any other.
     */
    private function decide(EventChangeRequest $request, EventChangeRequestState $state, Person $by, ?string $declineReason): void
    {
        $request->state = $state;
        $request->decided_by_person_id = $by->id;
        $request->decided_at = CarbonImmutable::instance($this->days->now());
        $request->decline_reason = $declineReason;
        $request->save();
    }

    /**
     * A refusal of the move's times or place, naming the fields as asking sends them.
     *
     * @param  Refusal  $refusal  The refusal of giving the class its meetings.
     */
    private static function asAsked(Refusal $refusal): Refusal
    {
        $fields = [];
        foreach ($refusal->fields as $field => $words) {
            $fields[$field === 'place.areaId' ? 'areaId' : $field] = $words;
        }

        return new Refusal($refusal->code, $refusal->message, $refusal->devMessage, $fields);
    }

    /**
     * The refusal of a second request while one waits, carrying the one waiting.
     *
     * @param  EventChangeRequest  $pending  The request waiting.
     */
    private static function pending(EventChangeRequest $pending): Refusal
    {
        return new Refusal(RefusalCode::ChangeRequestPending, 'This class has a request waiting for an admin already. Withdraw it first, or wait for the answer.', 'One request of a class waits at a time.', changeRequest: ['id' => $pending->public_id, 'type' => $pending->type->value]);
    }

    /**
     * The refusal of a request that is no longer waiting.
     */
    private static function decided(): Refusal
    {
        return new Refusal(RefusalCode::ChangeRequestDecided, 'This request was decided or withdrawn already.', 'The request is not pending.');
    }
}
