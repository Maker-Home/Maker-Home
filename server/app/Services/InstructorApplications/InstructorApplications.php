<?php

declare(strict_types=1);

namespace App\Services\InstructorApplications;

use App\Contracts\EventGround\CourseInstructorList;
use App\Contracts\HookAnnouncer;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\EventAudience;
use App\Enums\InstructorApplications\InstructorApplicationEnd;
use App\Enums\InstructorApplications\InstructorApplicationStatus;
use App\Models\Courses\Course;
use App\Models\InstructorApplications\InstructorApplication;
use App\Models\People\Person;
use App\Services\Courses\CourseInstructors;
use App\Services\Courses\Courses;
use App\Services\Courses\InstructorNeeds;
use App\Services\Events\EventDays;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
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
 * A member, or a person on the list of instructors of a course in use, applies to teach a course that
 * needs more instructors ({@see InstructorNeeds}), with a few words on what they know of it. Who may apply
 * is one decision, {@see self::applyRefusal()}, which a course's answer also gives its reader. One open
 * application is held for a person and a course, under the person's lock and by the database. An admin
 * who manages events accepts it, which certifies the person to teach the course through
 * {@see CourseInstructors::add()} in the same transaction, so the course's certification is granted, made
 * first where the course names none, and the person is active for the course at once; a refusal there
 * undoes the whole acceptance. An admin declines it with a reason ({@see self::decline()}); the person
 * alone withdraws it ({@see self::withdraw()}). An application stays open, whatever the course needs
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
     * @param  Courses  $courses  Finds a course by its id.
     * @param  CourseInstructorList  $courseInstructors  Whether the person is on a course's list of instructors.
     * @param  InstructorNeeds  $needs  Whether the course needs more instructors.
     * @param  CourseInstructors  $instructors  Certifies the person to teach the course.
     * @param  HookAnnouncer  $hooks  Announces each application made, accepted, declined and withdrawn.
     * @param  EventDays  $days  The time now.
     * @param  NamedLock  $locks  The lock of one person's applications.
     * @param  LoggerInterface  $log  The log.
     * @param  KeyColumns  $keyColumns  Writes who ended it, the integration key's column once it is there.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private InstructorApplicationReader $reader,
        private Courses $courses,
        private CourseInstructorList $courseInstructors,
        private InstructorNeeds $needs,
        private CourseInstructors $instructors,
        private HookAnnouncer $hooks,
        private EventDays $days,
        private NamedLock $locks,
        private LoggerInterface $log,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Apply to teach a course, under the person's lock.
     *
     * @param  Person  $person  Who applies, for themselves.
     * @param  string  $courseId  The course's public id.
     * @param  string  $note  What they know of it.
     * @param  ?Refusal  $notMember  Null for a person who is a member now; for anyone else, the refusal
     *                               with code `audienceExcludes` that names the members.
     * @return InstructorApplication|Refusal A refusal as {@see self::applyRefusal()} gives it.
     *
     * @throws \RuntimeException When another act on the person's applications did not finish in time.
     */
    public function apply(Person $person, string $courseId, string $note, ?Refusal $notMember): InstructorApplication|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($person, $courseId, $note, $notMember): InstructorApplication|Refusal {
                $this->lockPerson($person->id);
                $course = $this->courses->record($courseId);
                $refusal = $this->applyRefusal(
                    $notMember,
                    $notMember !== null && $this->courseInstructors->teachesAny($person->id),
                    $course,
                    $course !== null && $this->courseInstructors->instructorsAmong($course->id, [$person->id]) !== [],
                    $course !== null && ($this->needs->of([$course])[$course->id] ?? false),
                    $course !== null && $this->reader->openFor($person->id, $course->id) !== null,
                );
                if ($refusal !== null || $course === null) {
                    return $refusal ?? self::unknownCourse();
                }
                $application = new InstructorApplication([
                    'person_id' => $person->id,
                    'course_id' => $course->id,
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
                    'courseId' => $course->public_id,
                ]);
                $this->log->info('A person applied to teach a course', ['instructorApplicationId' => $application->public_id, 'courseId' => $course->public_id]);

                return $application;
            });
        } catch (UniqueConstraintViolationException) {
            $course = $this->courses->record($courseId);

            return self::alreadyApplied($course === null ? 'this course' : $course->name);
        }
    }

    /**
     * Why a person may not apply to teach a course now, or null where they may: the one decision applying
     * is taken by, which a course's answer also gives its reader as whether they may apply, so the two
     * never differ. In order: `audienceExcludes`, naming the members, for a person who is not a member now
     * and is on the list of instructors of no course in use; `unknownReference` naming `courseId` for a
     * course not found or retired; `audienceExcludes`, the refusal given, for a person who is not a member
     * and a course for members; `alreadyInstructor` for a person on the course's list of instructors;
     * `instructorsNotNeeded` for a course that does not need more instructors now; `alreadyApplied` where
     * the person has an open application for it.
     *
     * @param  ?Refusal  $notMember  Null for a person who is a member now; for anyone else, the refusal
     *                               with code `audienceExcludes` that names the members.
     * @param  bool  $teachesAny  Whether the person is on the list of instructors of a course in use ({@see CourseInstructorList::teachesAny()}).
     * @param  ?Course  $course  The course; null for none on record.
     * @param  bool  $listed  Whether the person is on the course's list of instructors.
     * @param  bool  $needsMore  Whether the course needs more instructors ({@see InstructorNeeds}).
     * @param  bool  $applied  Whether the person has an open application for the course.
     */
    public function applyRefusal(?Refusal $notMember, bool $teachesAny, ?Course $course, bool $listed, bool $needsMore, bool $applied): ?Refusal
    {
        if ($notMember !== null && ! $teachesAny) {
            return new Refusal(RefusalCode::AudienceExcludes, 'Only members can apply to teach. A membership in good standing opens it.', 'The person is not a member now, and is on the list of instructors of no course in use.', audience: $notMember->audience);
        }
        if ($course === null || $course->retired_at !== null) {
            return self::unknownCourse();
        }
        if ($course->audience === EventAudience::Members && $notMember !== null) {
            return $notMember;
        }
        if ($listed) {
            return new Refusal(RefusalCode::AlreadyInstructor, "You teach {$course->name} already.", 'The person is on the list of instructors of the course.', ['courseId' => 'You teach it already.']);
        }
        if (! $needsMore) {
            return new Refusal(RefusalCode::InstructorsNotNeeded, "You can't apply to teach {$course->name} now. You can when it needs more instructors.", 'The course does not need more instructors now.', ['courseId' => 'Needs no more instructors now.']);
        }
        if ($applied) {
            return self::alreadyApplied($course->name);
        }

        return null;
    }

    /**
     * Accept an open application: the person is certified to teach the course and is active for it, all in
     * one transaction with the application's end.
     *
     * @param  InstructorApplication  $application  The application.
     * @param  ActedBy  $by  Who accepts it: a person, or an integration key.
     * @param  Caller  $caller  Who is calling, who must be allowed to grant the course's certification, and
     *                          to define one where the course names none yet.
     * @return InstructorApplication|Refusal A refusal: `applicationEnded` for an application ended
     *                                       already; or what {@see CourseInstructors::add()} refuses
     *                                       (`permissionMissing` or `secondFactorNeeded` for a caller who
     *                                       may not grant or define the certification, `unknownReference`
     *                                       naming `courseId` for a course retired since, `notFound` for a
     *                                       certification deleted, or what the grant refuses:
     *                                       `notGrantedByHand`, `identityCheckNeeded`,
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
                $course = Course::query()->whereKey($locked->course_id)->firstOrFail();
                $added = $this->instructors->add($caller, $course, $person);
                if ($added instanceof Refusal) {
                    throw new InstructorApplicationRefused($added);
                }
                $this->end($locked, InstructorApplicationEnd::Accepted, $by, null);
                $this->announce(HookName::InstructorApplicationAccepted, $locked, $person->public_id, $course->public_id);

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
     * @return InstructorApplication|Refusal A refusal with code `notFound` for another person's application,
     *                                       which the operation's permission answers so before it is asked.
     */
    public function withdraw(InstructorApplication $application, Person $by): InstructorApplication|Refusal
    {
        if ($by->id !== $application->person_id) {
            return StandardRefusals::notFound();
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
     * End as withdrawn the later of two open applications for one course that a merge would leave on one
     * person, so the person kept holds one (MEM-14): inside the merge's transaction, before the people move.
     *
     * @param  Person  $from  The person merged away.
     * @param  Person  $to  The person kept.
     */
    public function beforeMerge(Person $from, Person $to): void
    {
        $kept = InstructorApplication::query()->where('person_id', $to->id)->whereNull('ended_at')->get()->keyBy('course_id');
        foreach (InstructorApplication::query()->where('person_id', $from->id)->whereNull('ended_at')->orderBy('id')->get() as $application) {
            $other = $kept->get($application->course_id);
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
            (string) Course::query()->whereKey($application->course_id)->value('public_id'),
        );
    }

    /**
     * Announce a hook of an application.
     *
     * @param  HookName  $hook  The hook.
     * @param  InstructorApplication  $application  The application, locked.
     * @param  string  $personId  The public id of the person who applied.
     * @param  string  $courseId  The course's public id.
     */
    private function announce(HookName $hook, InstructorApplication $application, string $personId, string $courseId): void
    {
        $this->hooks->announce($hook, [
            'instructorApplicationId' => $application->public_id,
            'personId' => $personId,
            'courseId' => $courseId,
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
        if (! $this->locks->takeForTransaction(self::PERSON_LOCK.$personKey, self::LOCK_WAIT_SECONDS, $this->connections->connection())) {
            throw new \RuntimeException('Another act on the person\'s instructor applications did not finish in time.');
        }
    }

    /**
     * The refusal of a course not found or retired.
     */
    private static function unknownCourse(): Refusal
    {
        return new Refusal(RefusalCode::UnknownReference, 'That course is not offered. Choose another.', 'No course offered now has that id.', ['courseId' => 'No such course is offered.']);
    }

    /**
     * The refusal of a second open application.
     *
     * @param  string  $courseName  The course's name.
     */
    private static function alreadyApplied(string $courseName): Refusal
    {
        return new Refusal(RefusalCode::AlreadyApplied, "You have applied to teach {$courseName} already. An admin will answer.", 'The person has an open application for the course.', ['courseId' => 'Applied already.']);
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
