<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Contracts\HookAnnouncer;
use App\Contracts\NamedLock;
use App\Contracts\Sessions\ProgramInstructorList;
use App\Contracts\Sessions\ProgramRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Sessions\SessionPlaceType;
use App\Enums\TeachingOffers\TeachingOfferEnd;
use App\Enums\TeachingOffers\TeachingOfferStatus;
use App\Http\Middleware\ResolveInputIds;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Models\TeachingOffers\TeachingOffer;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionScheduling;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Sessions\SessionInput;
use App\Support\Sessions\SessionPlaceInput;
use App\Support\Sessions\SessionTimesInput;
use App\Support\TeachingOffers\TeachingOfferAcceptance;
use App\Support\TeachingOffers\TeachingOfferInput;
use App\Support\TeachingOffers\TeachingOfferRefused;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;

/**
 * Offers to teach (docs/design.md EVT-18, W-51): the one place an offer is made, accepted and ended.
 *
 * One of a program's instructors offers to teach the program, while it needs a teacher, with the starts they
 * can teach, or a session of it that is coming with no instructor ({@see TeacherNeeds}). One open offer is
 * held for an instructor and a program, and one for an instructor and a class, under the instructor's lock
 * and by the database. An admin who manages events accepts it: for a class, the instructor is added to the
 * class's instructors through {@see SessionInstructors::add()}, under the session's lock and with every bound
 * it has; for a program, a
 * draft class of the program is made at the start chosen through {@see SessionRepository::create()}, as an admin's
 * making of a class is, a double booking of its area refused as for anyone until it is allowed, and the
 * instructor is named on it. A refusal part way undoes the whole acceptance. An admin declines it with a
 * reason ({@see self::decline()}); its instructor alone withdraws it ({@see self::withdraw()}). Each is announced, and the instructor is told of an acceptance and
 * of a refusal by those hooks. Nothing here names a person who asked for the program.
 */
final readonly class TeachingOffers
{
    /** The most starts one offer for a program holds. */
    public const int MOST_STARTS = 5;

    /** The lock of one instructor's offers, before the person's row key. */
    private const string PERSON_LOCK = 'teachingOffers.person.';

    /** How long to wait for that lock, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  TeachingOfferReader  $reader  The offers there already.
     * @param  TeacherNeeds  $needs  Whether the program or the class needs a teacher.
     * @param  ProgramInstructorList  $programInstructors  Whether the person is on the program's list of instructors.
     * @param  SessionRepository  $sessions  Makes the class of an offer for a program.
     * @param  SessionInstructors  $instructors  Names the instructor on the class.
     * @param  HookAnnouncer  $hooks  Announces each offer made, accepted, declined and withdrawn.
     * @param  SessionDays  $days  The time now.
     * @param  NamedLock  $locks  The lock of one instructor's offers.
     * @param  LoggerInterface  $log  The log.
     * @param  KeyColumns  $keyColumns  Writes who ended it, the integration key's column once it is there.
     * @param  ProgramRepository  $programs  The program a session of an offer for a program is made under.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private TeachingOfferReader $reader,
        private TeacherNeeds $needs,
        private ProgramInstructorList $programInstructors,
        private SessionRepository $sessions,
        private SessionInstructors $instructors,
        private HookAnnouncer $hooks,
        private SessionDays $days,
        private NamedLock $locks,
        private LoggerInterface $log,
        private KeyColumns $keyColumns,
        private ProgramRepository $programs,
    ) {}

    /**
     * Offer to teach a program or a session of it, under the instructor's lock.
     *
     * @param  Person  $person  Who offers, for themselves.
     * @param  TeachingOfferInput  $input  What they offer.
     * @return TeachingOffer|Refusal A refusal: `unknownReference` naming `programId` for a program not found
     *                               or retired, or `sessionId` for a class not found, of no program, a draft
     *                               or private, before anything else is asked; `invalidArgument` naming
     *                               `starts.N` for a start that is not later than now, more than a year
     *                               ahead, or the same second as one before it;
     *                               `notProgramInstructor` for a person not on the program's list of
     *                               instructors; `teacherNotNeeded` for a program or a class that needs no
     *                               teacher now; `alreadyOffered` where the person has an open offer for it.
     *
     * @throws \RuntimeException When another act on the person's offers did not finish in time.
     */
    public function offer(Person $person, TeachingOfferInput $input): TeachingOffer|Refusal
    {
        $session = null;
        if ($input->forSession) {
            $session = $input->session;
            // A draft or a private class is one the caller may not read, so it is answered as one not there (SEC-10).
            $readable = $session !== null && $session->published_at !== null && ! $session->private;
            $program = ! $readable ? null : Program::query()->whereKey($session->program_id)->first();
            if ($session === null || $program === null) {
                return ResolveInputIds::unknown('sessionId');
            }
        } else {
            $program = $input->program;
            if ($program === null || $program->retired_at !== null) {
                return ResolveInputIds::unknown('programId');
            }
        }
        $refused = self::startsRefused($input->starts, $this->days->now());
        if ($refused instanceof Refusal) {
            return $refused;
        }
        if ($this->programInstructors->listInstructors($program->id, [$person->id]) === []) {
            return self::notInstructor($program);
        }
        $needed = $session === null ? $this->needs->programNeedsOne($program) : $this->needs->classNeedsOne($session);
        if (! $needed) {
            return $session === null
                ? new Refusal(RefusalCode::TeacherNotNeeded, "You can't offer to teach {$program->name} now. You can once enough people ask for it and no class of it is scheduled.", 'The program does not need a teacher now.', ['programId' => 'Needs no teacher now.'])
                : new Refusal(RefusalCode::TeacherNotNeeded, "You can't offer to teach this class. It has an instructor, or it has started.", 'The class is not a coming class with no instructor.', ['sessionId' => 'Needs no teacher now.']);
        }
        try {
            return $this->connections->connection()->transaction(function () use ($person, $input, $program, $session): TeachingOffer|Refusal {
                $this->lockPerson($person->id);
                if ($this->reader->openFor($person->id, $program->id, $session?->id) !== null) {
                    return self::alreadyOffered($session !== null);
                }
                $offer = new TeachingOffer([
                    'person_id' => $person->id,
                    'program_id' => $program->id,
                    'session_id' => $session?->id,
                    'starts' => implode(',', array_map(static fn (\DateTimeImmutable $start): string => CarbonImmutable::instance($start)->utc()->format('Y-m-d\TH:i:s\Z'), $input->starts)),
                    'note' => $input->note,
                    'ended_at' => null,
                    'ended_as' => null,
                    ...$this->keyColumns->columns(ActedBy::system(), 'teaching_offers', 'ended'),
                    'end_reason' => null,
                ]);
                $offer->save();
                $this->hooks->announce(HookName::TeachingOfferCreated, [
                    'teachingOfferId' => $offer->public_id,
                    'personId' => $person->public_id,
                    'programId' => $program->public_id,
                    'sessionId' => $session?->public_id,
                ]);
                $this->log->info('An instructor offered to teach', ['teachingOfferId' => $offer->public_id, 'programId' => $program->public_id]);

                return $offer;
            });
        } catch (UniqueConstraintViolationException) {
            return self::alreadyOffered($session !== null);
        }
    }

    /**
     * Accept an open offer: the instructor is put on its class, or a draft session of its program is made at
     * the start chosen with them on it, all in one transaction.
     *
     * @param  TeachingOffer  $offer  The offer.
     * @param  ActedBy  $by  Who accepts it: a person, or an integration key.
     * @param  TeachingOfferAcceptance  $acceptance  For an offer for a program, the class to make.
     * @param  ?\Closure(): bool  $readsEverySession  For a double booking, whether the caller may read every session; null to name every session.
     * @return TeachingOffer|Refusal A refusal: `offerEnded` for an offer ended already; `invalidArgument` naming
     *                               `startsAt` where an offer for a program is sent none, or a field sent for
     *                               an offer for a class; what {@see SessionRepository::create()} refuses of the class
     *                               (`unknownReference` naming an area's `areaId`, `invalidArgument` naming `endsAt` for a
     *                               class with no end and no length to take it from, or `areas` at fault, `areaClash`); or what
     *                               {@see SessionInstructors::add()} refuses (`notProgramInstructor` for an
     *                               instructor taken off the program's list since, `sessionCanceled`, or
     *                               `invalidArgument` naming `personIds` past the most instructors of a class).
     *
     * @throws \LogicException Never: an offer for a program is accepted only with a start.
     */
    public function accept(TeachingOffer $offer, ActedBy $by, TeachingOfferAcceptance $acceptance, ?\Closure $readsEverySession = null): TeachingOffer|Refusal
    {
        if ($offer->forProgram() && $acceptance->startsAt === null) {
            return StandardRefusals::invalidArgument(['startsAt' => 'Choose when the class starts.'], 'An offer for a program is accepted with the start of the class made of it.');
        }
        if (! $offer->forProgram() && $acceptance->sent !== []) {
            return StandardRefusals::invalidArgument([$acceptance->sent[0] => 'An offer for a class is accepted as it is.'], 'An offer for a class takes no start, end or area.');
        }
        try {
            return $this->connections->connection()->transaction(function () use ($offer, $by, $acceptance, $readsEverySession): TeachingOffer|Refusal {
                $locked = TeachingOffer::query()->whereKey($offer->id)->lockForUpdate()->firstOrFail();
                if ($locked->ended_as !== null) {
                    return self::ended($locked);
                }
                $instructor = Person::query()->whereKey($locked->person_id)->firstOrFail();
                $program = Program::query()->whereKey($locked->program_id)->firstOrFail();
                if ($locked->forProgram()) {
                    $place = $acceptance->areas === null ? null : new SessionPlaceInput(SessionPlaceType::Area);
                    $made = $this->sessions->create($this->programs->getByKeys([$program->id])[$program->id] ?? throw new \LogicException('An offer names a program on record.'), new SessionInput([]), null, $place, new SessionTimesInput($acceptance->startsAt ?? throw new \LogicException('An offer for a program is accepted with a start.'), $acceptance->endsAt, $acceptance->areas ?? []), $acceptance->allowDoubleBooking, $readsEverySession);
                    if ($made instanceof Refusal) {
                        throw new TeachingOfferRefused($made);
                    }
                    $session = $made;
                    $named = $this->instructors->set($session, [$instructor]);
                } else {
                    $session = Session::query()->whereKey((int) $locked->session_id)->firstOrFail();
                    $named = $this->instructors->add($session, $instructor);
                }
                if ($named instanceof Refusal) {
                    throw new TeachingOfferRefused($named);
                }
                $this->end($locked, TeachingOfferEnd::Accepted, $by, null);
                $locked->session_id = $session->id;
                $locked->save();
                $this->hooks->announce(HookName::TeachingOfferAccepted, [
                    'teachingOfferId' => $locked->public_id,
                    'personId' => $instructor->public_id,
                    'programId' => $program->public_id,
                    'sessionId' => $session->public_id,
                ]);

                return $locked;
            });
        } catch (TeachingOfferRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Withdraw an offer, by its own instructor alone: it ends as withdrawn. One ended already is answered
     * as it stands.
     *
     * @param  TeachingOffer  $offer  The offer.
     * @param  Person  $by  Who withdraws it.
     * @return TeachingOffer The offer, withdrawn or as it stands.
     *
     * @throws \LogicException For another person's offer, which the operation refuses first.
     */
    public function withdraw(TeachingOffer $offer, Person $by): TeachingOffer
    {
        if ($by->id !== $offer->person_id) {
            throw new \LogicException('Only the instructor who made an offer withdraws it: the operation refuses anyone else first.');
        }

        return $this->connections->connection()->transaction(function () use ($offer, $by): TeachingOffer {
            $locked = TeachingOffer::query()->whereKey($offer->id)->lockForUpdate()->firstOrFail();
            if ($locked->ended_as !== null) {
                return $locked;
            }
            $this->end($locked, TeachingOfferEnd::Withdrawn, ActedBy::person($by), null);
            $this->announceEnd(HookName::TeachingOfferWithdrawn, $locked);

            return $locked;
        });
    }

    /**
     * Decline an open offer, by an admin, with a reason its instructor is told.
     *
     * @param  TeachingOffer  $offer  The offer.
     * @param  ActedBy  $by  Who declines it: a person, or an integration key.
     * @param  string  $reason  Why, as the instructor reads it.
     * @return TeachingOffer|Refusal A refusal with code `offerEnded` for an offer ended already.
     */
    public function decline(TeachingOffer $offer, ActedBy $by, string $reason): TeachingOffer|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($offer, $by, $reason): TeachingOffer|Refusal {
            $locked = TeachingOffer::query()->whereKey($offer->id)->lockForUpdate()->firstOrFail();
            if ($locked->ended_as !== null) {
                return self::ended($locked, 'decline');
            }
            $this->end($locked, TeachingOfferEnd::Declined, $by, $reason);
            $this->announceEnd(HookName::TeachingOfferDeclined, $locked);

            return $locked;
        });
    }

    /**
     * Announce that an offer ended, withdrawn or declined.
     *
     * @param  HookName  $hook  The hook.
     * @param  TeachingOffer  $offer  The offer, locked.
     */
    private function announceEnd(HookName $hook, TeachingOffer $offer): void
    {
        $this->hooks->announce($hook, [
            'teachingOfferId' => $offer->public_id,
            'personId' => (string) Person::query()->whereKey($offer->person_id)->value('public_id'),
            'programId' => (string) Program::query()->whereKey($offer->program_id)->value('public_id'),
        ]);
    }

    /**
     * End as withdrawn the later of two open offers for one program, or for one class, that a merge would
     * leave on one person, so the person kept holds one (MEM-14): inside the merge's transaction, before the
     * people move.
     *
     * @param  Person  $from  The person merged away.
     * @param  Person  $to  The person kept.
     */
    public function beforeMerge(Person $from, Person $to): void
    {
        $kept = TeachingOffer::query()->where('person_id', $to->id)->whereNull('ended_at')->get()->all();
        foreach (TeachingOffer::query()->where('person_id', $from->id)->whereNull('ended_at')->orderBy('id')->get()->all() as $offer) {
            foreach ($kept as $other) {
                if ($other->program_id === $offer->program_id && $other->session_id === $offer->session_id) {
                    $this->end($other->id > $offer->id ? $other : $offer, TeachingOfferEnd::Withdrawn, ActedBy::system(), null);
                }
            }
        }
    }

    /**
     * End an offer once, with how, by whom and why.
     *
     * @param  TeachingOffer  $offer  The offer, locked.
     * @param  TeachingOfferEnd  $as  How it ends.
     * @param  ActedBy  $by  Who ended it: a person, an integration key, or the system.
     * @param  ?string  $reason  An admin's reason; null for none.
     */
    private function end(TeachingOffer $offer, TeachingOfferEnd $as, ActedBy $by, ?string $reason): void
    {
        $offer->ended_at = CarbonImmutable::instance($this->days->now());
        $offer->ended_as = $as;
        $offer->fill($this->keyColumns->columns($by, 'teaching_offers', 'ended'));
        $offer->end_reason = $reason;
        $offer->save();
        $this->log->info('An offer to teach ended', ['teachingOfferId' => $offer->public_id, 'as' => $as->value]);
    }

    /**
     * Take the lock of one person's offers for the rest of the transaction.
     *
     * @param  int  $personKey  The person's row key.
     *
     * @throws \RuntimeException When another act did not let go in time.
     */
    private function lockPerson(int $personKey): void
    {
        if (! $this->locks->acquireForTransaction(self::PERSON_LOCK.$personKey, self::LOCK_WAIT_SECONDS, $this->connections->connection())) {
            throw new \RuntimeException('Another act on the person\'s offers to teach did not finish in time.');
        }
    }

    /**
     * The refusal of the first start offered that is not later than now, is more than
     * {@see SessionScheduling::MOST_DAYS_AHEAD} days ahead, as an instructor's own scheduling is bounded
     * (EVT-11), or is the same second as one before it, compared as moments kept to the second; null
     * where none is.
     *
     * @param  list<\DateTimeImmutable>  $starts  The starts, in the order sent.
     * @param  \DateTimeImmutable  $now  The moment now.
     */
    private static function startsRefused(array $starts, \DateTimeImmutable $now): ?Refusal
    {
        $latest = $now->modify('+'.SessionScheduling::MOST_DAYS_AHEAD.' days');
        $seen = [];
        foreach ($starts as $index => $start) {
            if ($start <= $now) {
                return StandardRefusals::invalidArgument(["starts.{$index}" => 'The start time must be in the future.'], 'A start offered is not later than now.');
            }
            if ($start > $latest) {
                return StandardRefusals::invalidArgument(["starts.{$index}" => 'You can offer a date at most a year ahead.'], 'A start offered is more than '.SessionScheduling::MOST_DAYS_AHEAD.' days ahead.');
            }
            // Compared as an offer keeps its starts, to the second.
            $moment = $start->format('U');
            if (in_array($moment, $seen, true)) {
                return StandardRefusals::invalidArgument(["starts.{$index}" => 'You gave this date already.'], 'A start offered is the same second as one before it.');
            }
            $seen[] = $moment;
        }

        return null;
    }

    /**
     * The refusal of a person who is not on the program's list of instructors.
     *
     * @param  Program  $program  The program.
     */
    private static function notInstructor(Program $program): Refusal
    {
        return new Refusal(RefusalCode::NotProgramInstructor, "You can't offer to teach {$program->name}. Only its instructors can.", 'The person is not on the list of instructors of the program.');
    }

    /**
     * The refusal of a second open offer.
     *
     * @param  bool  $forSession  Whether it is for a class, and not the program itself.
     */
    private static function alreadyOffered(bool $forSession): Refusal
    {
        return new Refusal(RefusalCode::AlreadyOffered, 'You have offered to teach this already. An admin will answer your offer.', 'The person has an open offer for it.', [$forSession ? 'sessionId' : 'programId' => 'Offered already.']);
    }

    /**
     * The refusal of accepting or declining an offer that ended.
     *
     * @param  TeachingOffer  $offer  The offer.
     * @param  'accept'|'decline'  $act  What was asked.
     */
    private static function ended(TeachingOffer $offer, string $act = 'accept'): Refusal
    {
        $status = TeachingOfferStatus::of($offer->ended_as)->value;

        return new Refusal(RefusalCode::OfferEnded, "You can't {$act} this offer. It was {$status} already.", 'The offer ended already.');
    }
}
