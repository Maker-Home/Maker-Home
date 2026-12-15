<?php

declare(strict_types=1);

namespace App\Services\InstructorApplications;

use App\Contracts\HookAnnouncer;
use App\Contracts\NamedLock;
use App\Contracts\Sessions\ProgramInstructorList;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\InstructorApplications\InstructorApplicationEnd;
use App\Enums\InstructorApplications\InstructorApplicationStatus;
use App\Enums\Sessions\ProgramAudience;
use App\Http\Middleware\ResolveInputIds;
use App\Models\InstructorApplications\InstructorApplication;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Programs\ProgramInstructors;
use App\Services\Programs\Programs;
use App\Services\Sessions\SessionDays;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\InstructorApplications\InstructorApplicationRefused;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;

/**
 * Instructor applications (docs/design.md EVT-41): the one place an application is made, accepted and
 * ended.
 *
 * A member, or a person on the list of instructors of a program in use, applies to teach any program not
 * retired, whether it needs more instructors or not, with a few words on what they know of it. Who may apply
 * is one decision, {@see self::applyRefusal()}, which a program's answer also gives its reader. One open
 * application is held for a person and a program, under the person's lock and by the database. An admin
 * who manages sessions accepts it, which certifies the person to teach the program through
 * {@see ProgramInstructors::add()} in the same transaction, so the program's certification is granted, made
 * first where the program names none, and the person is active for the program at once; a refusal there
 * undoes the whole acceptance. An admin declines it with a reason ({@see self::decline()}); the person
 * alone withdraws it ({@see self::withdraw()}). An application stays open, whatever the program needs
 * meanwhile, until one of the three ends it. Each is announced, and the person is told of an acceptance
 * and of a refusal by those hooks.
 */
final readonly class InstructorApplications
{
    /** The lock of one person's applications, before the person's row key. */
    private const string PERSON_LOCK = 'instructorApplications.person.';

    /** How long to wait for that lock, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  InstructorApplicationReader  $reader  The applications there already.
     * @param  Programs  $programs  Finds a program by its id.
     * @param  ProgramInstructorList  $programInstructors  Whether the person is on a program's list of instructors.
     * @param  ProgramInstructors  $instructors  Certifies the person to teach the program.
     * @param  HookAnnouncer  $hooks  Announces each application made, accepted, declined and withdrawn.
     * @param  SessionDays  $days  The time now.
     * @param  NamedLock  $locks  The lock of one person's applications.
     * @param  LoggerInterface  $log  The log.
     * @param  KeyColumns  $keyColumns  Writes who ended it, the integration key's column once it is there.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private InstructorApplicationReader $reader,
        private Programs $programs,
        private ProgramInstructorList $programInstructors,
        private ProgramInstructors $instructors,
        private HookAnnouncer $hooks,
        private SessionDays $days,
        private NamedLock $locks,
        private LoggerInterface $log,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Apply to teach a program, under the person's lock.
     *
     * @param  Person  $person  Who applies, for themselves.
     * @param  string  $programId  The program's public id.
     * @param  string  $note  What they know of it.
     * @param  ?Refusal  $notMember  Null for a person who is a member now; for anyone else, the refusal
     *                               with code `audienceExcludes` that names the members.
     * @return InstructorApplication|Refusal A refusal as {@see self::applyRefusal()} gives it.
     *
     * @throws \RuntimeException When another act on the person's applications did not finish in time.
     */
    public function apply(Person $person, string $programId, string $note, ?Refusal $notMember): InstructorApplication|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($person, $programId, $note, $notMember): InstructorApplication|Refusal {
                $this->lockPerson($person->id);
                $program = $this->programs->record($programId);
                $refusal = $this->applyRefusal(
                    $notMember,
                    $notMember !== null && $this->programInstructors->hasSchedulableProgram($person->id),
                    $program,
                    $program !== null && $this->programInstructors->listInstructors($program->id, [$person->id]) !== [],
                    $program !== null && $this->reader->openFor($person->id, $program->id) !== null,
                );
                if ($refusal !== null || $program === null) {
                    return $refusal ?? self::unknownProgram();
                }
                $application = new InstructorApplication([
                    'person_id' => $person->id,
                    'program_id' => $program->id,
                    'note' => $note,
                    'ended_at' => null,
                    'ended_as' => null,
                    ...$this->keyColumns->columns(ActedBy::system(), 'instructor_applications', 'ended'),
                    'end_reason' => null,
                ]);
                $application->save();
                $this->hooks->announce(HookName::InstructorApplicationCreated, [
                    'instructorApplicationId' => $application->public_id,
                    'personId' => $person->public_id,
                    'programId' => $program->public_id,
                ]);
                $this->log->info('A person applied to teach a program', ['instructorApplicationId' => $application->public_id, 'programId' => $program->public_id]);

                return $application;
            });
        } catch (UniqueConstraintViolationException) {
            $program = $this->programs->record($programId);

            return self::alreadyApplied($program === null ? 'this program' : $program->name);
        }
    }

    /**
     * Why a person may not apply to teach a program now, or null where they may: the one decision applying
     * is taken by, which a program's answer also gives its reader as whether they may apply, so the two
     * never differ. In order: `audienceExcludes`, naming the members, for a person who is not a member now
     * and is on the list of instructors of no program in use; `unknownReference` naming `programId` for a
     * program not found or retired; `audienceExcludes`, the refusal given, for a person who is not a member
     * and a program for members; `alreadyInstructor` for a person on the program's list of instructors;
     * `alreadyApplied` where the person has an open application for it.
     *
     * @param  ?Refusal  $notMember  Null for a person who is a member now; for anyone else, the refusal
     *                               with code `audienceExcludes` that names the members.
     * @param  bool  $teachesAny  Whether the person is on the list of instructors of a program in use ({@see ProgramInstructorList::hasSchedulableProgram()}).
     * @param  ?Program  $program  The program; null for none on record.
     * @param  bool  $listed  Whether the person is on the program's list of instructors.
     * @param  bool  $applied  Whether the person has an open application for the program.
     */
    public function applyRefusal(?Refusal $notMember, bool $teachesAny, ?Program $program, bool $listed, bool $applied): ?Refusal
    {
        if ($notMember !== null && ! $teachesAny) {
            return new Refusal(RefusalCode::AudienceExcludes, 'Only members can apply to teach. A membership in good standing opens it.', 'The person is not a member now, and is on the list of instructors of no program in use.', audience: $notMember->audience);
        }
        if ($program === null || $program->retired_at !== null) {
            return self::unknownProgram();
        }
        if ($program->audience === ProgramAudience::Members && $notMember !== null) {
            return $notMember;
        }
        if ($listed) {
            return new Refusal(RefusalCode::AlreadyInstructor, "You teach {$program->name} already.", 'The person is on the list of instructors of the program.', ['programId' => 'You teach it already.']);
        }
        if ($applied) {
            return self::alreadyApplied($program->name);
        }

        return null;
    }

    /**
     * Accept an open application: the person is certified to teach the program and is active for it, all in
     * one transaction with the application's end.
     *
     * @param  InstructorApplication  $application  The application.
     * @param  ActedBy  $by  Who accepts it: a person, or an integration key.
     * @param  Caller  $caller  Who is calling, who must be allowed to grant the program's certification, and
     *                          to define one where the program names none yet.
     * @return InstructorApplication|Refusal A refusal: `applicationEnded` for an application ended
     *                                       already; or what {@see ProgramInstructors::add()} refuses
     *                                       (`permissionMissing` or `secondFactorNeeded` for a caller who
     *                                       may not grant or define the certification, `unknownReference`
     *                                       naming `programId` for a program retired since, `notFound` for a
     *                                       certification deleted, or what the grant refuses:
     *                                       `requirementsNotMet`,
     *                                       `renewalMethodNotAllowed`, `ownRecord`, `permissionNotHeld`),
     *                                       after which nothing has changed and the application is open.
     */
    public function accept(InstructorApplication $application, ActedBy $by, Caller $caller): InstructorApplication|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($application, $by, $caller): InstructorApplication|Refusal {
                $locked = InstructorApplication::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
                if ($locked->ended_as !== null) {
                    return self::ended($locked, 'accept');
                }
                $person = Person::query()->whereKey($locked->person_id)->firstOrFail();
                $program = Program::query()->whereKey($locked->program_id)->firstOrFail();
                $added = $this->instructors->add($caller, $program, $person);
                if ($added instanceof Refusal) {
                    throw new InstructorApplicationRefused($added);
                }
                $this->end($locked, InstructorApplicationEnd::Accepted, $by, null);
                $this->announce(HookName::InstructorApplicationAccepted, $locked, $person->public_id, $program->public_id);

                return $locked;
            });
        } catch (InstructorApplicationRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Decline an open application, by an admin, with a reason the person is told.
     *
     * @param  InstructorApplication  $application  The application.
     * @param  ActedBy  $by  Who declines it: a person, or an integration key.
     * @param  string  $reason  Why, as the person reads it.
     * @return InstructorApplication|Refusal A refusal with code `applicationEnded` for an application ended already.
     */
    public function decline(InstructorApplication $application, ActedBy $by, string $reason): InstructorApplication|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($application, $by, $reason): InstructorApplication|Refusal {
            $locked = InstructorApplication::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
            if ($locked->ended_as !== null) {
                return self::ended($locked, 'decline');
            }
            $this->end($locked, InstructorApplicationEnd::Declined, $by, $reason);
            $this->announceEnd(HookName::InstructorApplicationDeclined, $locked);

            return $locked;
        });
    }

    /**
     * Withdraw an application, by the person who applied alone: it ends as withdrawn. One ended already is
     * answered as it stands.
     *
     * @param  InstructorApplication  $application  The application.
     * @param  Person  $by  Who withdraws it.
     * @return InstructorApplication The application, withdrawn or as it stands.
     *
     * @throws \LogicException For another person's application, which the operation refuses first.
     */
    public function withdraw(InstructorApplication $application, Person $by): InstructorApplication
    {
        if ($by->id !== $application->person_id) {
            throw new \LogicException('Only the person who applied withdraws an application: the operation refuses anyone else first.');
        }

        return $this->connections->connection()->transaction(function () use ($application, $by): InstructorApplication {
            $locked = InstructorApplication::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
            if ($locked->ended_as !== null) {
                return $locked;
            }
            $this->end($locked, InstructorApplicationEnd::Withdrawn, ActedBy::person($by), null);
            $this->announceEnd(HookName::InstructorApplicationWithdrawn, $locked);

            return $locked;
        });
    }

    /**
     * End as withdrawn the later of two open applications for one program that a merge would leave on one
     * person, so the person kept holds one (MEM-14): inside the merge's transaction, before the people move.
     *
     * @param  Person  $from  The person merged away.
     * @param  Person  $to  The person kept.
     */
    public function beforeMerge(Person $from, Person $to): void
    {
        $kept = InstructorApplication::query()->where('person_id', $to->id)->whereNull('ended_at')->get()->keyBy('program_id');
        foreach (InstructorApplication::query()->where('person_id', $from->id)->whereNull('ended_at')->orderBy('id')->get() as $application) {
            $other = $kept->get($application->program_id);
            if ($other instanceof InstructorApplication) {
                $this->end($other->id > $application->id ? $other : $application, InstructorApplicationEnd::Withdrawn, ActedBy::system(), null);
            }
        }
    }

    /**
     * Announce that an application ended, withdrawn or declined.
     *
     * @param  HookName  $hook  The hook.
     * @param  InstructorApplication  $application  The application, locked.
     */
    private function announceEnd(HookName $hook, InstructorApplication $application): void
    {
        $this->announce(
            $hook,
            $application,
            (string) Person::query()->whereKey($application->person_id)->value('public_id'),
            (string) Program::query()->whereKey($application->program_id)->value('public_id'),
        );
    }

    /**
     * Announce a hook of an application.
     *
     * @param  HookName  $hook  The hook.
     * @param  InstructorApplication  $application  The application, locked.
     * @param  string  $personId  The public id of the person who applied.
     * @param  string  $programId  The program's public id.
     */
    private function announce(HookName $hook, InstructorApplication $application, string $personId, string $programId): void
    {
        $this->hooks->announce($hook, [
            'instructorApplicationId' => $application->public_id,
            'personId' => $personId,
            'programId' => $programId,
        ]);
    }

    /**
     * End an application once, with how, by whom and why.
     *
     * @param  InstructorApplication  $application  The application, locked.
     * @param  InstructorApplicationEnd  $as  How it ends.
     * @param  ActedBy  $by  Who ended it: a person, an integration key, or the system.
     * @param  ?string  $reason  An admin's reason; null for none.
     */
    private function end(InstructorApplication $application, InstructorApplicationEnd $as, ActedBy $by, ?string $reason): void
    {
        $application->ended_at = CarbonImmutable::instance($this->days->now());
        $application->ended_as = $as;
        $application->fill($this->keyColumns->columns($by, 'instructor_applications', 'ended'));
        $application->end_reason = $reason;
        $application->save();
        $this->log->info('An instructor application ended', ['instructorApplicationId' => $application->public_id, 'as' => $as->value]);
    }

    /**
     * Take the lock of one person's applications for the rest of the transaction.
     *
     * @param  int  $personKey  The person's row key.
     *
     * @throws \RuntimeException When another act did not let go in time.
     */
    private function lockPerson(int $personKey): void
    {
        if (! $this->locks->acquireForTransaction(self::PERSON_LOCK.$personKey, self::LOCK_WAIT_SECONDS, $this->connections->connection())) {
            throw new \RuntimeException('Another act on the person\'s instructor applications did not finish in time.');
        }
    }

    /**
     * The refusal of a program not found or retired.
     */
    private static function unknownProgram(): Refusal
    {
        return ResolveInputIds::unknown('programId');
    }

    /**
     * The refusal of a second open application.
     *
     * @param  string  $programName  The program's name.
     */
    private static function alreadyApplied(string $programName): Refusal
    {
        return new Refusal(RefusalCode::AlreadyApplied, "You have applied to teach {$programName} already. An admin will answer.", 'The person has an open application for the program.', ['programId' => 'Applied already.']);
    }

    /**
     * The refusal of accepting or declining an application that ended.
     *
     * @param  InstructorApplication  $application  The application.
     * @param  'accept'|'decline'  $act  What was asked.
     */
    private static function ended(InstructorApplication $application, string $act): Refusal
    {
        $status = InstructorApplicationStatus::of($application->ended_as)->value;

        return new Refusal(RefusalCode::ApplicationEnded, "You can't {$act} this application. It was {$status} already.", 'The application ended already.');
    }
}
