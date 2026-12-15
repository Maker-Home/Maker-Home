<?php

declare(strict_types=1);

namespace App\Services\SessionRequests;

use App\Contracts\HookAnnouncer;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\SessionRequests\SessionRequestEnd;
use App\Enums\SessionRequests\SessionRequestsFrom;
use App\Enums\SessionRequests\TimeOfDay;
use App\Enums\SessionRequests\Weekday;
use App\Enums\Sessions\ProgramAudience;
use App\Http\Middleware\ResolveInputIds;
use App\Jobs\SessionRequests\SendSessionRequestNotice;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\SessionRequests\SessionRequest;
use App\Models\Sessions\Session;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Programs\Programs;
use App\Services\Sessions\SessionDays;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\SessionRequests\SessionRequestAsk;
use App\Support\SessionRequests\SessionRequestChange;
use App\Support\SessionRequests\SessionRequestSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;

/**
 * Session requests (docs/design.md EVT-17): the one place a request is made, changed and ended. A person
 * asks for a program, or suggests a class that does not exist yet; asking is refused while a class of the
 * program is coming, since the person registers or joins its waitlist instead. One open request is held for
 * a person and a program. When a session of the program is published, every open request for it ends as
 * scheduled, in the publishing's own listener, and its person is told at once; a class canceled opens
 * again the requests it ended. Each act on one person's requests runs under that person's lock.
 */
final readonly class SessionRequests
{
    /** The most suggestions one person has open and not yet put under a program. */
    public const int MOST_OPEN_SUGGESTIONS = 5;

    /** The lock of one person's requests, before the person's row key. */
    private const string PERSON_LOCK = 'sessionRequests.person.';

    /** How long to wait for that lock, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  SessionRequestReader  $reader  The requests and the coming sessiones.
     * @param  Programs  $programs  Finds a program by its id.
     * @param  HookAnnouncer  $hooks  Announces each request made, scheduled and closed.
     * @param  Dispatcher  $jobs  Pushes the notices.
     * @param  SettingsReader  $settings  Who may ask.
     * @param  SessionDays  $days  The time now.
     * @param  NamedLock  $locks  The lock of one person's requests.
     * @param  KeyColumns  $keyColumns  Writes who ended a request, the integration key's column once it is there.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private SessionRequestReader $reader,
        private Programs $programs,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private SettingsReader $settings,
        private SessionDays $days,
        private NamedLock $locks,
        private KeyColumns $keyColumns,
        private LoggerInterface $log,
    ) {}

    /**
     * Ask for a program to be scheduled, or suggest a class, under the person's lock.
     *
     * @param  Person  $person  Who asks, for themselves.
     * @param  SessionRequestAsk  $ask  What they ask for.
     * @param  ?Refusal  $notMember  Null for a person who is a member now; for anyone else, the refusal
     *                               with code `audienceExcludes` that names the members.
     * @return SessionRequest|Refusal A refusal: `audienceExcludes` for a person who is not a member where the
     *                                setting lets only members ask, or the program is for members;
     *                                `unknownReference` naming `programId` for a program not found or retired;
     *                                `sessionScheduled` while a session of the program is coming;
     *                                `alreadyRequested` where the person has an open request for it;
     *                                `overLimit` past the open suggestions one person may have;
     *                                `unknownReference` naming `suggestion.areaId` for an area not found or
     *                                retired.
     *
     * @throws \RuntimeException When another act on the person's requests did not finish in time.
     */
    public function request(Person $person, SessionRequestAsk $ask, ?Refusal $notMember): SessionRequest|Refusal
    {
        $asker = $this->askerRefusal($notMember);
        if ($asker !== null) {
            return $asker;
        }
        if ($ask->programId === null && ($ask->areaUnknown || $ask->area?->retired_at !== null)) {
            return ResolveInputIds::unknown('suggestion.areaId');
        }
        try {
            return $this->connections->connection()->transaction(function () use ($person, $ask, $notMember): SessionRequest|Refusal {
                $this->lockPerson($person->id);
                $program = null;
                if ($ask->programId !== null) {
                    $program = $this->programs->record($ask->programId);
                    $refusal = $this->programAskRefusal(
                        $notMember,
                        $program,
                        $program !== null && $this->reader->comingClassOf($program->id) !== null,
                        $program !== null && $this->reader->openFor($person->id, $program->id) !== null,
                    );
                    if ($refusal !== null) {
                        return $refusal;
                    }
                } elseif ($this->reader->openSuggestionCount($person->id) >= self::MOST_OPEN_SUGGESTIONS) {
                    $over = StandardRefusals::overLimit();

                    return new Refusal($over->code, 'You have '.self::MOST_OPEN_SUGGESTIONS.' suggestions waiting already. Withdraw one, or wait for an admin to answer them.', 'One person has at most '.self::MOST_OPEN_SUGGESTIONS.' open suggestions not yet put under a program.');
                }
                $request = new SessionRequest([
                    'person_id' => $person->id,
                    'program_id' => $program?->id,
                    'suggested_name' => $program === null ? $ask->suggestedName : null,
                    'suggested_description' => $program === null ? $ask->suggestedDescription : null,
                    'weekdays' => self::weekdayText($ask->weekdays),
                    'times_of_day' => self::timeText($ask->timesOfDay),
                    'ended_at' => null,
                    'ended_as' => null,
                    'ended_by_person_id' => null,
                    'end_reason' => null,
                    'session_id' => null,
                    'area_id' => $program === null ? $ask->area?->id : null,
                ]);
                $request->save();
                $this->hooks->announce(HookName::SessionRequestCreated, ['sessionRequestId' => $request->public_id, 'personId' => $person->public_id, 'programId' => $program?->public_id, 'suggestion' => $program === null, 'areaId' => $program === null ? $ask->area?->public_id : null]);
                $this->log->info('A class was asked for', ['sessionRequestId' => $request->public_id, 'programId' => $program?->public_id]);

                return $request;
            });
        } catch (UniqueConstraintViolationException) {
            return self::alreadyRequested();
        }
    }

    /**
     * Change a request's days and times, put a suggestion under a program and change the area it names, under its
     * person's lock. Only a caller who manages the request, and not only their own, puts a suggestion under a
     * program or changes its area; a steward of an area names only an area under their limits, and never none.
     *
     * @param  SessionRequest  $request  The request.
     * @param  SessionRequestChange  $change  What changes.
     * @param  bool  $byRole  Whether the caller manages the request, and not only their own.
     * @param  ?list<int>  $areaKeys  The row keys of the areas the caller may name; null for any.
     * @return SessionRequest|Refusal A refusal: `invalidArgument` naming `programId` or `areaId` for a request that is no
     *                                suggestion; `permissionMissing` for a program or an area sent by a caller
     *                                who manages only their own, and for no area sent by a steward;
     *                                `unknownReference` naming `programId` for a program not found or retired,
     *                                and naming `areaId` for an area not found, retired or not the caller's;
     *                                for an open request, `sessionScheduled` while a session of the program is
     *                                coming and `alreadyRequested` where its person has an open request for
     *                                the program.
     *
     * @throws \RuntimeException When another act on the person's requests did not finish in time.
     */
    public function change(SessionRequest $request, SessionRequestChange $change, bool $byRole, ?array $areaKeys = null): SessionRequest|Refusal
    {
        if (($change->programId !== null || $change->areaSent) && ! $byRole) {
            return StandardRefusals::permissionMissing(Permission::EventsSessionRequestEdit);
        }
        if ($change->areaSent) {
            if ($change->areaUnknown || $change->area?->retired_at !== null || ($areaKeys !== null && $change->area !== null && ! in_array($change->area->id, $areaKeys, true))) {
                return ResolveInputIds::unknown('areaId');
            }
            if ($areaKeys !== null && $change->area === null) {
                return StandardRefusals::permissionMissing(Permission::EventsSessionRequestEdit);
            }
        }
        try {
            return $this->connections->connection()->transaction(function () use ($request, $change): SessionRequest|Refusal {
                $this->lockPerson($request->person_id);
                $locked = SessionRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
                if ($change->areaSent) {
                    if ($locked->suggested_name === null) {
                        return StandardRefusals::invalidArgument(['areaId' => 'Only a suggestion names an area.'], 'The request asks for a program, and names no area.');
                    }
                    $locked->area_id = $change->area?->id;
                }
                if ($change->programId !== null) {
                    if ($locked->suggested_name === null) {
                        return StandardRefusals::invalidArgument(['programId' => 'Only a suggestion is put under a program.'], 'The request asks for a program already, and its program does not change.');
                    }
                    $program = $this->openProgram($change->programId);
                    if ($program === null) {
                        return self::unknownProgram();
                    }
                    if ($locked->ended_at === null && $locked->program_id !== $program->id) {
                        $refusal = $this->scheduleRefusal($this->reader->comingClassOf($program->id) !== null, $this->reader->openFor($locked->person_id, $program->id) !== null);
                        if ($refusal !== null) {
                            return $refusal;
                        }
                    }
                    $locked->program_id = $program->id;
                }
                if ($change->weekdays !== null) {
                    $locked->weekdays = self::weekdayText($change->weekdays);
                }
                if ($change->timesOfDay !== null) {
                    $locked->times_of_day = self::timeText($change->timesOfDay);
                }
                $locked->save();

                return $locked;
            });
        } catch (UniqueConstraintViolationException) {
            return self::alreadyRequested();
        }
    }

    /**
     * Withdraw a request: by its person it ends as withdrawn, and by an admin as closed, with a reason its
     * person is told. One ended already is answered as it stands.
     *
     * @param  SessionRequest  $request  The request.
     * @param  ActedBy  $by  Who withdraws it: a person, or an integration key, which is never the request's
     *                       own person and closes it as an admin does.
     * @param  ?string  $reason  An admin's reason; null from its person.
     * @return SessionRequest|Refusal A refusal with code `invalidArgument` naming `reason` for an admin who gives
     *                                none, or a person who gives one for their own request.
     *
     * @throws \RuntimeException When another act on the person's requests did not finish in time.
     */
    public function withdraw(SessionRequest $request, ActedBy $by, ?string $reason): SessionRequest|Refusal
    {
        $own = $by->person !== null && $by->person->id === $request->person_id;
        if ($own && $reason !== null) {
            return StandardRefusals::invalidArgument(['reason' => 'A reason is given only when an admin closes another person\'s request.'], 'A person withdraws their own request with no reason.');
        }
        if (! $own && $reason === null) {
            return StandardRefusals::invalidArgument(['reason' => 'Say why. The person is told.'], 'An admin closes another person\'s request with a reason.');
        }

        return $this->connections->connection()->transaction(function () use ($request, $by, $reason, $own): SessionRequest {
            $this->lockPerson($request->person_id);
            $locked = SessionRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($locked->ended_at !== null) {
                return $locked;
            }
            $this->end($locked, $own ? SessionRequestEnd::Withdrawn : SessionRequestEnd::Closed, $by, $own ? null : $reason, null);
            if (! $own) {
                $this->hooks->announce(HookName::SessionRequestClosed, ['sessionRequestId' => $locked->public_id, 'personId' => $this->personIdOf($locked), 'programId' => $this->programIdOf($locked)]);
                $this->jobs->dispatch(new SendSessionRequestNotice(SessionRequestNotices::CLOSED, $locked->public_id));
            }

            return $locked;
        });
    }

    /**
     * End as scheduled every open request for the program of a class that was published, and tell each
     * person at once: the publishing's listener, in a transaction of its own. A class that is not a coming
     * class of a program ends nothing, nor does one whose requests were ended already.
     *
     * @param  Session  $session  The class published.
     * @return int How many requests it ended.
     */
    public function scheduled(Session $session): int
    {
        return $this->connections->connection()->transaction(function () use ($session): int {
            $locked = Session::query()->whereKey($session->id)->firstOrFail();
            if (! $this->reader->isComingClass($locked)) {
                return 0;
            }
            $ended = 0;
            foreach ($this->reader->openForProgram($locked->program_id) as $open) {
                $this->lockPerson($open->person_id);
                $request = SessionRequest::query()->whereKey($open->id)->lockForUpdate()->firstOrFail();
                if ($request->ended_at !== null) {
                    continue;
                }
                $this->end($request, SessionRequestEnd::Scheduled, ActedBy::system(), null, $locked->id);
                $this->hooks->announce(HookName::SessionRequestScheduled, ['sessionRequestId' => $request->public_id, 'personId' => $this->personIdOf($request), 'programId' => $this->programIdOf($request), 'sessionId' => $locked->public_id]);
                $this->jobs->dispatch(new SendSessionRequestNotice(SessionRequestNotices::SCHEDULED, $request->public_id));
                $ended++;
            }

            return $ended;
        });
    }

    /**
     * Open again each request a canceled session's publishing ended, in a transaction of its own: the
     * cancel's listener. A request is left as it is where its person has asked for the program again since.
     *
     * @param  Session  $session  The class canceled.
     * @return int How many requests it opened again.
     */
    public function reopen(Session $session): int
    {
        return $this->connections->connection()->transaction(function () use ($session): int {
            $opened = 0;
            foreach ($this->reader->scheduledBy($session) as $scheduled) {
                $this->lockPerson($scheduled->person_id);
                $request = SessionRequest::query()->whereKey($scheduled->id)->lockForUpdate()->firstOrFail();
                if ($request->ended_as !== SessionRequestEnd::Scheduled || $request->program_id === null || $this->reader->openFor($request->person_id, $request->program_id) !== null) {
                    continue;
                }
                $request->ended_at = null;
                $request->ended_as = null;
                $request->fill($this->keyColumns->columns(ActedBy::system(), 'session_requests', 'ended'));
                $request->session_id = null;
                $request->save();
                $this->log->info('A session request was opened again, as its class was canceled', ['sessionRequestId' => $request->public_id]);
                $opened++;
            }

            return $opened;
        });
    }

    /**
     * End as withdrawn the later of two open requests for one program that a merge would leave on one
     * person, so the person kept holds one (MEM-14): inside the merge's transaction, before the people move.
     *
     * @param  Person  $from  The person merged away.
     * @param  Person  $to  The person kept.
     */
    public function beforeMerge(Person $from, Person $to): void
    {
        $kept = SessionRequest::query()->where('person_id', $to->id)->whereNull('ended_at')->whereNotNull('program_id')->get()->keyBy('program_id');
        foreach (SessionRequest::query()->where('person_id', $from->id)->whereNull('ended_at')->whereNotNull('program_id')->orderBy('id')->get() as $request) {
            $other = $kept->get($request->program_id);
            if ($other instanceof SessionRequest) {
                $this->end($other->id > $request->id ? $other : $request, SessionRequestEnd::Withdrawn, ActedBy::system(), null, null);
            }
        }
    }

    /**
     * Why a person may not ask for a program now, or null where they may: the one decision asking for a
     * program is taken by, which a program's answer also gives its reader as whether they may ask, so the two
     * never differ. In order: `audienceExcludes` for a person who is not a member where the setting lets
     * only members ask; `unknownReference` naming `programId` for a program not found or retired;
     * `audienceExcludes`, the refusal given, for a person who is not a member and a program for members;
     * `sessionScheduled` while a session of the program is coming; `alreadyRequested` where the person has an
     * open request for it.
     *
     * @param  ?Refusal  $notMember  Null for a person who is a member now; for anyone else, the refusal
     *                               with code `audienceExcludes` that names the members.
     * @param  ?Program  $program  The program; null for none on record.
     * @param  bool  $sessionComing  Whether a session of the program is coming ({@see SessionRequestReader::comingClassOf()}).
     * @param  bool  $requested  Whether the person has an open request for the program.
     */
    public function programAskRefusal(?Refusal $notMember, ?Program $program, bool $sessionComing, bool $requested): ?Refusal
    {
        $asker = $this->askerRefusal($notMember);
        if ($asker !== null) {
            return $asker;
        }
        if ($program === null || $program->retired_at !== null) {
            return self::unknownProgram();
        }
        if ($program->audience === ProgramAudience::Members && $notMember !== null) {
            return $notMember;
        }

        return $this->scheduleRefusal($sessionComing, $requested);
    }

    /**
     * The refusal of a person who is not a member where the setting lets only members ask; null for
     * anyone else.
     *
     * @param  ?Refusal  $notMember  Null for a person who is a member now; for anyone else, the refusal
     *                               with code `audienceExcludes` that names the members.
     */
    private function askerRefusal(?Refusal $notMember): ?Refusal
    {
        if ($notMember !== null && $this->settings->text(SessionRequestSettings::CLASS_REQUESTS_FROM) === SessionRequestsFrom::Members->value) {
            return new Refusal(RefusalCode::AudienceExcludes, 'Only members can show interest in a class. A membership in good standing opens it.', 'The setting sessionRequestsFrom lets only members ask, and the person is not one now.', audience: $notMember->audience);
        }

        return null;
    }

    /**
     * The refusal of an open request for a program: `sessionScheduled` while a session of it is coming, and
     * `alreadyRequested` where the person has an open request for it.
     *
     * @param  bool  $sessionComing  Whether a session of the program is coming.
     * @param  bool  $requested  Whether the person has an open request for the program.
     */
    private function scheduleRefusal(bool $sessionComing, bool $requested): ?Refusal
    {
        if ($sessionComing) {
            return new Refusal(RefusalCode::SessionScheduled, 'A class of this program is scheduled. Register for it, or join its waitlist.', 'A published class of the program has not started yet.', ['programId' => 'A class is scheduled.']);
        }
        if ($requested) {
            return self::alreadyRequested();
        }

        return null;
    }

    /**
     * A program offered now, by its public id; null for one not found or retired.
     *
     * @param  string  $programId  Its public id.
     */
    private function openProgram(string $programId): ?Program
    {
        $program = $this->programs->record($programId);

        return $program === null || $program->retired_at !== null ? null : $program;
    }

    /**
     * End a request once, with how, by whom, why and the class that ended it.
     *
     * @param  SessionRequest  $request  The request, locked.
     * @param  SessionRequestEnd  $as  How it ends.
     * @param  ActedBy  $by  Who ended it: a person, an integration key, or the system.
     * @param  ?string  $reason  An admin's reason; null for none.
     * @param  ?int  $sessionKey  The class that ended it; null for none.
     */
    private function end(SessionRequest $request, SessionRequestEnd $as, ActedBy $by, ?string $reason, ?int $sessionKey): void
    {
        $request->ended_at = CarbonImmutable::instance($this->days->now());
        $request->ended_as = $as;
        $request->fill($this->keyColumns->columns($by, 'session_requests', 'ended'));
        $request->end_reason = $reason;
        $request->session_id = $sessionKey;
        $request->save();
        $this->log->info('A session request ended', ['sessionRequestId' => $request->public_id, 'as' => $as->value]);
    }

    /**
     * Take the lock of one person's requests for the rest of the transaction.
     *
     * @param  int  $personKey  The person's row key.
     *
     * @throws \RuntimeException When another act did not let go in time.
     */
    private function lockPerson(int $personKey): void
    {
        if (! $this->locks->acquireForTransaction(self::PERSON_LOCK.$personKey, self::LOCK_WAIT_SECONDS, $this->connections->connection())) {
            throw new \RuntimeException('Another act on the person\'s session requests did not finish in time.');
        }
    }

    /**
     * The public id of a request's person.
     *
     * @param  SessionRequest  $request  The request.
     */
    private function personIdOf(SessionRequest $request): string
    {
        return (string) Person::query()->whereKey($request->person_id)->value('public_id');
    }

    /**
     * The public id of a request's program; null for a suggestion not yet put under one.
     *
     * @param  SessionRequest  $request  The request.
     */
    private function programIdOf(SessionRequest $request): ?string
    {
        if ($request->program_id === null) {
            return null;
        }
        $id = Program::query()->whereKey($request->program_id)->value('public_id');

        return is_string($id) ? $id : null;
    }

    /**
     * The refusal of a program not found or retired.
     */
    private static function unknownProgram(): Refusal
    {
        return ResolveInputIds::unknown('programId');
    }

    /**
     * The refusal of a second open request for one program.
     */
    private static function alreadyRequested(): Refusal
    {
        return new Refusal(RefusalCode::AlreadyRequested, 'You\'re already interested in this class. You\'ll be told if it is scheduled.', 'The person has an open request for the program.', ['programId' => 'You\'re already interested.']);
    }

    /**
     * The days, in the order of the week, as stored.
     *
     * @param  list<Weekday>  $days  The days.
     */
    private static function weekdayText(array $days): string
    {
        $values = array_map(static fn (Weekday $day): string => $day->value, $days);

        return implode(',', array_values(array_filter(array_map(static fn (Weekday $day): string => $day->value, Weekday::cases()), static fn (string $day): bool => in_array($day, $values, true))));
    }

    /**
     * The times, in the order of the day, as stored.
     *
     * @param  list<TimeOfDay>  $times  The times.
     */
    private static function timeText(array $times): string
    {
        $values = array_map(static fn (TimeOfDay $time): string => $time->value, $times);

        return implode(',', array_values(array_filter(array_map(static fn (TimeOfDay $time): string => $time->value, TimeOfDay::cases()), static fn (string $time): bool => in_array($time, $values, true))));
    }
}
