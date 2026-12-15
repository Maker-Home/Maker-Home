<?php

declare(strict_types=1);

namespace App\Services\SessionChangeRequests;

use App\Contracts\RateLimits\MadeLimit;
use App\Contracts\Sessions\AreaRepository;
use App\Contracts\Sessions\Teaching;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\SessionChangeRequests\SessionChangeRequestState;
use App\Enums\SessionChangeRequests\SessionChangeRequestType;
use App\Enums\Sessions\SessionPlaceType;
use App\Jobs\SessionChangeRequests\SendSessionChangedByInstructorNotice;
use App\Jobs\SessionChangeRequests\SendSessionChangeRequestNotice;
use App\Models\People\Person;
use App\Models\SessionChangeRequests\SessionChangeRequest;
use App\Models\Sessions\Session;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionScheduling;
use App\Support\ActedBy;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\SessionChangeRequests\RefusedChange;
use App\Support\SessionChangeRequests\SessionChangeRequestAsk;
use App\Support\Sessions\BookedArea;
use App\Support\Sessions\BookedAreaInput;
use App\Support\Sessions\SessionPlaceInput;
use App\Support\Sessions\SessionSchedule;
use App\Support\Sessions\SessionTimesInput;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;

/**
 * Requests to move or cancel a class (docs/design.md EVT-11): the one place a request is made, withdrawn,
 * approved and declined. An instructor asks, saying what is wanted and why; one request of a class waits
 * at a time. While nobody is signed up for the class, the instructor's move or cancel is made at once and
 * no admin decides it, unless the session has started; each made at once counts toward the classes the person schedules in a day. Otherwise an admin approves it, and the move or the cancel is then made by the same code an admin's own
 * move or cancel runs ({@see SessionRepository}), with everyone registered told and refunds where owed, in the one
 * transaction that marks the request approved; or declines it with words of their own. The instructor is
 * told either way. Each act runs with the class locked first and then the request, the order a move or a
 * cancel of the class takes, so a request decided twice at once is decided once.
 *
 * A move asked is bounded as an instructor's own scheduling is ({@see SessionScheduling::outOfBounds()}),
 * and is kept as it would be made: its start, its end, an end left out worked out when it is asked from
 * the program's length as it is then, and the areas it would book, so a later change of the length changes
 * nothing of a request that waits, and what is approved is what was asked.
 */
final readonly class SessionChangeRequests
{
    /** How a moment is kept in a request's areas. */
    private const string MOMENT = 'Y-m-d\TH:i:s.u\Z';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  SessionRepository  $repository  Checks a move, and makes the move or the cancel once approved.
     * @param  AreaRepository  $areas  The area a move names.
     * @param  SessionScheduling  $scheduling  The bounds of what an instructor schedules.
     * @param  Teaching  $teaching  Whether the person who asks teaches the class, asked again under its lock.
     * @param  SessionDays  $days  The moment now.
     * @param  SessionSignUps  $signUps  Whether anybody is signed up for the class, asked under its lock.
     * @param  Dispatcher  $jobs  Pushes the notices.
     * @param  LoggerInterface  $log  The log.
     * @param  MadeLimit  $made  Asks and counts each change made at once against the classes the person schedules in a day.
     * @param  KeyColumns  $keyColumns  Writes who decided it, the integration key's column once it is there.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private SessionRepository $repository,
        private AreaRepository $areas,
        private SessionScheduling $scheduling,
        private Teaching $teaching,
        private SessionDays $days,
        private SessionSignUps $signUps,
        private Dispatcher $jobs,
        private LoggerInterface $log,
        private MadeLimit $made,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Ask for a class to be moved or canceled, with the class locked. While nobody is signed up for it
     * ({@see SessionSignUps}), the change is made at once, in the same transaction, by the code an approval
     * runs, so every rule of a move or a cancel holds as it does there: the request is kept as made and
     * approved in one moment with nobody who decided it, a request of the class that was waiting is
     * withdrawn as any change of the class withdraws it, the events role is told, and the change counts
     * toward the classes the person schedules in a day. Once somebody is signed up, and once the class has
     * started, the request waits for an admin, and a reason is needed.
     *
     * @param  Session  $session  The class, which the person teaches.
     * @param  Person  $by  Who asks.
     * @param  SessionChangeRequestAsk  $ask  What they ask, and why.
     * @param  ?\Closure(): bool  $readsEverySession  Whether the person may read every session, asked only of a double booking with a session they may not otherwise read, whose title is then named; null to name every session.
     * @return SessionChangeRequest|Refusal|RefusalResponse A refusal: `permissionMissing` at the records for a
     *                                                      person who no longer teaches it, as the permission
     *                                                      step answers one, which the operation marks;
     *                                                      `changeRequestPending`, carrying the request
     *                                                      waiting, while somebody is signed up; `sessionCanceled`;
     *                                                      `sessionEnded` for a class that is over; `invalidArgument` for
     *                                                      a move that changes nothing, times at fault or past
     *                                                      what an instructor schedules, and naming `reason` for
     *                                                      none given where one is needed; `unknownReference`
     *                                                      naming an area's `areaId`;
     *                                                      for a change made at once, any refusal of making it,
     *                                                      `areaClash` among them, and the limiter's `overLimit`
     *                                                      with `Retry-After` for a person past the classes they
     *                                                      schedule in a day. A request that waits is never
     *                                                      refused for that number.
     */
    public function request(Session $session, Person $by, SessionChangeRequestAsk $ask, ?\Closure $readsEverySession = null): SessionChangeRequest|Refusal|RefusalResponse
    {
        try {
            return $this->connections->connection()->transaction(function () use ($session, $by, $ask, $readsEverySession): SessionChangeRequest|Refusal|RefusalResponse {
                $locked = Session::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
                // Asked again under the lock, so a person taken off the class meanwhile asks nothing.
                if (! $this->teaching->isSessionInstructor($by->id, $locked->id)) {
                    return StandardRefusals::recordRefused(Permission::EventsSessionChangeRequestMineCreate);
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
                    return SessionRepository::canceled();
                }
                $planned = null;
                $schedule = null;
                if ($ask->type === SessionChangeRequestType::Move) {
                    $times = $ask->times ?? throw new \LogicException('A move is asked with its times.');
                    $bounded = $this->scheduling->outOfBounds($locked->program_id, $times, $locked->starts_at->equalTo(CarbonImmutable::instance($times->startsAt)));
                    if ($bounded !== null) {
                        return $bounded;
                    }
                    $schedule = $this->askedSchedule($locked, $times, $ask->reason);
                    if ($schedule instanceof Refusal) {
                        return $schedule;
                    }
                    $would = $this->repository->wouldSchedule($locked, $schedule);
                    if ($would instanceof Refusal) {
                        return $would;
                    }
                    [$changes, $planned] = $would;
                    if (! $changes) {
                        return StandardRefusals::invalidArgument(['startsAt' => 'The class is at this time and in these areas already.'], 'The move asked changes neither the times nor the areas.');
                    }
                } elseif ($this->repository->isOver($locked)) {
                    return SessionRepository::ended();
                } elseif ($atOnce && ! $this->repository->hasStarted($locked) && $ask->reason === null) {
                    return StandardRefusals::invalidArgument(['reason' => 'Say why the class is canceled: people read it on the calendar.'], 'A cancel gives a reason, as an admin\'s own does.');
                }
                if ($atOnce && $this->repository->hasStarted($locked)) {
                    $atOnce = false;
                    $waits = $this->refusalOfWaiting($locked, $ask, 'This class has started, so an admin decides: say why, for the admin.');
                    if ($waits !== null) {
                        return $waits;
                    }
                }
                if ($atOnce) {
                    $over = $this->made->checkMade(RateLimitClass::SessionScheduling, $by->publicId());
                    if ($over !== null) {
                        return $over;
                    }
                }
                $request = new SessionChangeRequest([
                    'session_id' => $locked->id,
                    'requested_by_person_id' => $by->id,
                    'type' => $ask->type,
                    'starts_at' => $planned === null ? null : CarbonImmutable::instance($planned->span->start),
                    'ends_at' => $planned === null ? null : CarbonImmutable::instance($planned->span->end),
                    'areas' => $planned === null ? null : $this->areasKept($planned->areas),
                    'reason' => $ask->reason,
                    'state' => $atOnce ? SessionChangeRequestState::Approved : SessionChangeRequestState::Pending,
                    ...$this->keyColumns->columns(ActedBy::system(), 'session_change_requests', 'decided'),
                    // Made and decided in one moment, by no admin.
                    'decided_at' => $atOnce ? CarbonImmutable::instance($this->days->now()) : null,
                    'decline_reason' => null,
                ]);
                $request->save();
                if (! $atOnce) {
                    $this->log->info('A change to a class was asked for', ['sessionChangeRequestId' => $request->public_id, 'sessionId' => $locked->public_id, 'type' => $ask->type->value]);

                    return $request;
                }
                $made = $this->make($request, $locked, $schedule, $ask->reason, $ask->allowDoubleBooking, $readsEverySession);
                if ($made instanceof Refusal) {
                    throw new RefusedChange($made);
                }
                // Counted with the classes the person schedules, once made: a refused try costs nothing.
                $this->made->countMade(RateLimitClass::SessionScheduling, $by->publicId());
                $this->jobs->dispatch(new SendSessionChangedByInstructorNotice($request->public_id));
                $this->log->info('A class was changed by its instructor, nobody being signed up for it', ['sessionChangeRequestId' => $request->public_id, 'sessionId' => $locked->public_id, 'type' => $ask->type->value]);

                return $request;
            });
        } catch (RefusedChange $refused) {
            return $refused->refusal;
        } catch (UniqueConstraintViolationException) {
            $pending = SessionChangeRequest::query()->where('session_id', $session->id)->where('state', SessionChangeRequestState::Pending->value)->first();

            return $pending === null ? throw new \LogicException('A request was refused as a second pending one, and none is pending.') : self::pending($pending);
        }
    }

    /**
     * Withdraw a request, by the person who asked, while it waits.
     *
     * @param  SessionChangeRequest  $request  The request.
     * @param  Person  $by  Who withdraws it.
     * @return SessionChangeRequest|Refusal A refusal: `changeRequestDecided`.
     *
     * @throws \LogicException For a person who did not ask it, whom the operation refuses first.
     */
    public function withdraw(SessionChangeRequest $request, Person $by): SessionChangeRequest|Refusal
    {
        if ($request->requested_by_person_id !== $by->id) {
            throw new \LogicException('Only the person who asked a request withdraws it: the operation refuses anyone else first.');
        }

        return $this->connections->connection()->transaction(function () use ($request, $by): SessionChangeRequest|Refusal {
            $locked = $this->lock($request);
            if ($locked->state !== SessionChangeRequestState::Pending) {
                return self::decided();
            }
            $this->decide($locked, SessionChangeRequestState::Withdrawn, ActedBy::person($by), null);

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
     * @param  SessionChangeRequest  $request  The request.
     * @param  ActedBy  $by  The admin who approves it, or the integration key.
     * @param  bool  $allowDoubleBooking  Whether a move to a time its area is held is made all the same.
     * @param  ?string  $reason  What the move or the cancel tells everyone registered; null for the request's own.
     * @return SessionChangeRequest|Refusal A refusal: `changeRequestDecided`; for a move, any refusal of
     *                                      giving the class its times, `areaClash` among them; for a
     *                                      cancel, `sessionEnded`.
     */
    public function approve(SessionChangeRequest $request, ActedBy $by, bool $allowDoubleBooking, ?string $reason = null): SessionChangeRequest|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($request, $by, $allowDoubleBooking, $reason): SessionChangeRequest|Refusal {
                $locked = $this->lock($request);
                if ($locked->state !== SessionChangeRequestState::Pending) {
                    return self::decided();
                }
                // Marked first, so the move or the cancel made below does not withdraw it as moot.
                $this->decide($locked, SessionChangeRequestState::Approved, $by, null);
                $session = Session::query()->whereKey($locked->session_id)->firstOrFail();
                $schedule = $locked->type === SessionChangeRequestType::Move ? $this->scheduleOf($locked, $session, $reason) : null;
                $made = $this->make($locked, $session, $schedule, $reason ?? $locked->reason, $allowDoubleBooking);
                if ($made instanceof Refusal) {
                    throw new RefusedChange(new Refusal($made->code, $made->message, $made->devMessage));
                }
                $this->jobs->dispatch(new SendSessionChangeRequestNotice(SessionChangeRequestNotices::APPROVED, $locked->public_id));
                $this->log->info('A change to a class was approved', ['sessionChangeRequestId' => $locked->public_id, 'type' => $locked->type->value]);

                return $locked;
            });
        } catch (RefusedChange $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Decline a request, with words the instructor is told. Nothing of the class changes.
     *
     * @param  SessionChangeRequest  $request  The request.
     * @param  ActedBy  $by  The admin who declines it, or the integration key.
     * @param  string  $reason  Why, as the instructor reads it.
     * @return SessionChangeRequest|Refusal A refusal with code `changeRequestDecided`.
     */
    public function decline(SessionChangeRequest $request, ActedBy $by, string $reason): SessionChangeRequest|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($request, $by, $reason): SessionChangeRequest|Refusal {
            $locked = $this->lock($request);
            if ($locked->state !== SessionChangeRequestState::Pending) {
                return self::decided();
            }
            $this->decide($locked, SessionChangeRequestState::Declined, $by, $reason);
            $this->jobs->dispatch(new SendSessionChangeRequestNotice(SessionChangeRequestNotices::DECLINED, $locked->public_id));

            return $locked;
        });
    }

    /**
     * The times and place a move asks, whole, as giving the class its times takes them: its start, its end
     * and the areas it would book.
     *
     * @param  SessionChangeRequest  $request  A request to move the class.
     * @param  Session  $session  The class.
     * @param  ?string  $reason  What the move tells everyone registered; null for the request's own.
     *
     * @throws \LogicException For a request that asks no move.
     */
    public function scheduleOf(SessionChangeRequest $request, Session $session, ?string $reason = null): SessionSchedule
    {
        $moment = static fn (?string $value): ?\DateTimeImmutable => $value === null ? null : CarbonImmutable::parse($value)->utc()->toDateTimeImmutable();
        $areas = array_map(static fn (array $area): BookedAreaInput => new BookedAreaInput($area['areaId'], $moment($area['startsAt']), $moment($area['endsAt'])), $request->areas ?? []);
        $start = $request->starts_at ?? throw new \LogicException('A move asks a start.');
        $end = $request->ends_at ?? throw new \LogicException('A move asks an end.');

        return new SessionSchedule($start->toDateTimeImmutable(), $end->toDateTimeImmutable(), $areas === [] ? null : $areas, $areas === [] ? null : new SessionPlaceInput(SessionPlaceType::Area), $reason ?? $request->reason);
    }

    /**
     * Make the move or the cancel a request asks, as an admin's own is made: the one function an approval
     * and a change made at once both run, in the transaction that marked the request approved, which is
     * marked first so the change does not withdraw it as moot.
     *
     * @param  SessionChangeRequest  $request  The request, approved.
     * @param  Session  $session  The class.
     * @param  ?SessionSchedule  $schedule  For a move, the times and place it asks, whole; null for a cancel.
     * @param  ?string  $reason  What the move or the cancel tells everyone registered and the calendar; null for none.
     * @param  bool  $allowDoubleBooking  Whether a move to a time its area is held is made all the same.
     * @param  ?\Closure(): bool  $readsEverySession  Whether the person may read every session, for the words of a double booking; null to name every session.
     * @return Session|Refusal A refusal: for a move, any refusal of giving the class its times, `areaClash`
     *                         among them; for a cancel, `sessionEnded`.
     *
     * @throws \LogicException For a move given no times and place, or a cancel given no reason.
     */
    private function make(SessionChangeRequest $request, Session $session, ?SessionSchedule $schedule, ?string $reason, bool $allowDoubleBooking, ?\Closure $readsEverySession = null): Session|Refusal
    {
        if ($request->type === SessionChangeRequestType::Move) {
            return $this->repository->schedule($session, $schedule ?? throw new \LogicException('A move is made with its times and place.'), $allowDoubleBooking, $readsEverySession);
        }

        return $this->repository->cancel($session, $reason ?? throw new \LogicException('A cancel is made with a reason.'));
    }

    /**
     * Why a request that waits for an admin cannot be kept: no reason given, or one of the class waiting
     * already; null where it can.
     *
     * @param  Session  $session  The class, locked.
     * @param  SessionChangeRequestAsk  $ask  What is asked.
     * @param  string  $why  The words that say why an admin decides, for a reason left out.
     */
    private function refusalOfWaiting(Session $session, SessionChangeRequestAsk $ask, string $why): ?Refusal
    {
        if ($ask->reason === null) {
            return StandardRefusals::invalidArgument(['reason' => $why], 'A request that waits for an admin gives a reason.');
        }
        $pending = SessionChangeRequest::query()->where('session_id', $session->id)->where('state', SessionChangeRequestState::Pending->value)->first();

        return $pending === null ? null : self::pending($pending);
    }

    /**
     * The areas a move would book, as a request keeps them: each by its public id, with its part.
     *
     * @param  list<BookedArea>  $areas  The areas, in order.
     * @return list<array{areaId: string, startsAt: ?string, endsAt: ?string}>
     */
    private function areasKept(array $areas): array
    {
        $found = $this->areas->getByKeys(array_values(array_unique(array_map(static fn (BookedArea $area): int => $area->areaKey, $areas))));

        return array_map(static fn (BookedArea $area): array => [
            'areaId' => ($found[$area->areaKey] ?? throw new \LogicException('An area an event books is on record.'))->id,
            'startsAt' => $area->startsAt === null ? null : CarbonImmutable::instance($area->startsAt)->utc()->format(self::MOMENT),
            'endsAt' => $area->endsAt === null ? null : CarbonImmutable::instance($area->endsAt)->utc()->format(self::MOMENT),
        ], $areas);
    }

    /**
     * A move's times and place, as an instructor asks them: the start, the end, worked out from the program's
     * length where it is left out and the program states one, and the areas; the place is in areas where
     * areas are named, and the class's own place, with the areas it books, where none are.
     *
     * @param  Session  $session  The class.
     * @param  SessionTimesInput  $times  The times asked.
     * @param  ?string  $reason  Why; null for none given.
     * @return SessionSchedule|Refusal A refusal with code `invalidArgument` naming `areas` for a class with no
     *                                 place yet whose move names no area.
     */
    private function askedSchedule(Session $session, SessionTimesInput $times, ?string $reason): SessionSchedule|Refusal
    {
        $length = $this->repository->rulesOf($session)->program->lengthSeconds;
        $end = $times->endsAt ?? ($length === null ? null : $times->startsAt->modify("+{$length} seconds"));
        if ($times->areas !== []) {
            return new SessionSchedule($times->startsAt, $end, $times->areas, new SessionPlaceInput(SessionPlaceType::Area), $reason);
        }
        if (SessionRepository::storedPlace($session) === null) {
            return StandardRefusals::invalidArgument(['areas' => 'Name the areas: the class has no place yet.'], 'A move of a class with no place names its areas.');
        }

        return new SessionSchedule($times->startsAt, $end, null, null, $reason);
    }

    /**
     * A request read again under a lock, its class locked first, the order a move or a cancel takes.
     *
     * @param  SessionChangeRequest  $request  The request.
     */
    private function lock(SessionChangeRequest $request): SessionChangeRequest
    {
        Session::query()->whereKey($request->session_id)->lockForUpdate()->firstOrFail();

        return SessionChangeRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Mark a request decided, through the audit path.
     *
     * @param  SessionChangeRequest  $request  The request, locked.
     * @param  SessionChangeRequestState  $state  How it was decided.
     * @param  ActedBy  $by  Who decided it: a person, or an integration key; never the system, which
     *                       decides nothing here, so a request decided here is never read as made at once.
     * @param  ?string  $declineReason  An admin's words, for one declined; null for any other.
     */
    private function decide(SessionChangeRequest $request, SessionChangeRequestState $state, ActedBy $by, ?string $declineReason): void
    {
        $request->state = $state;
        $request->fill($this->keyColumns->columns($by, 'session_change_requests', 'decided'));
        $request->decided_at = CarbonImmutable::instance($this->days->now());
        $request->decline_reason = $declineReason;
        $request->save();
    }

    /**
     * The refusal of a second request while one waits, carrying the one waiting.
     *
     * @param  SessionChangeRequest  $pending  The request waiting.
     */
    private static function pending(SessionChangeRequest $pending): Refusal
    {
        return self::pendingRefusal($pending->public_id, $pending->type);
    }

    /**
     * The refusal of a second request while one waits, carrying the one waiting by its id and type: the one
     * sentence, which the practice session answers too (docs/design.md EVT-48).
     *
     * @param  string  $id  The id of the request waiting.
     * @param  SessionChangeRequestType  $type  What it asks.
     */
    public static function pendingRefusal(string $id, SessionChangeRequestType $type): Refusal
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
