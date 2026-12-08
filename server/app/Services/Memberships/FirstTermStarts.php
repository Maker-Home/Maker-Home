<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Courses\CourseStudents;
use App\Contracts\HookAnnouncer;
use App\Contracts\Memberships\Memberships;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\Billing\BillingDays;
use App\Support\ActedBy;
use App\Support\Memberships\FirstTermRefused;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * The start of a first term that waited for a course (docs/design.md MEM-24, MEM-6, PAY-33): the one writer
 * of it. A start is two records written once, in one transaction: a correction that ends the open span on the
 * start day plus one term less a day, recorded by what started it, and the account's billing day begun from
 * the start day ({@see BillingDays::begin()}). From then on the membership reads as any other: paid through
 * that day, its next term due the day after, on that billing day.
 *
 * Three things start it. The holder's completion of the plan's course, which the core listener of
 * `certification.granted` brings with the day of the grant ({@see startCompleted()}); the daily job, which
 * starts each term whose limit has run on the limit's day, and any whose completion the listener missed on the
 * day it runs ({@see startDue()}); and the payer's cancel during the wait, which starts the term that day so the
 * member finishes what they paid for ({@see cancel()}). The first two announce `membership.firstTermStarted`,
 * which tells the payer; a cancel tells by its own notice.
 *
 * Each start takes the membership's own lock first and reads the open span again under it, so two starts at
 * once write one, and a start of a term that started already writes nothing. The start day is never before
 * the first day of cover and never after today. A membership the import source bills is refused, as every
 * write of its dates is.
 */
final readonly class FirstTermStarts
{
    /** The start of each membership's lock name; the rest is its row key. */
    public const string LOCK = 'membership.firstTerm';

    /** How long a start waits for another start of the same membership, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each start runs in. Its default connection is asked at each call.
     * @param  NamedLock  $locks  The membership's lock.
     * @param  FirstTerms  $terms  Which first terms wait.
     * @param  Memberships  $memberships  Writes the correction and the cancel.
     * @param  BillingDays  $billingDays  Begins the account's billing day.
     * @param  CourseStudents  $students  Who has completed a course.
     * @param  HookAnnouncer  $hooks  Announces the start.
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @param  LoggerInterface  $log  The log.
     * @param  MembershipPlans  $plans  The plan a term is on.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private FirstTerms $terms,
        private Memberships $memberships,
        private BillingDays $billingDays,
        private CourseStudents $students,
        private HookAnnouncer $hooks,
        private MembershipDays $days,
        private LoggerInterface $log,
        private MembershipPlans $plans,
    ) {}

    /**
     * Whether a person has completed the course a plan's first term starts after, counting now, as the one
     * function that says who completed a course answers it (EVT-1). False for a plan that names none.
     *
     * @param  Plan  $plan  The plan.
     * @param  Person  $person  The person.
     */
    public function completes(Plan $plan, Person $person): bool
    {
        return $plan->first_term_course_id !== null && ($this->students->completedAmong($plan->first_term_course_id, [$person->id])[$person->id] ?? false);
    }

    /**
     * Whether the first term of a plan waits for its course, for a person who will hold it: the plan names a
     * course and the person, where one is on record, has not completed it.
     *
     * @param  Plan  $plan  The plan.
     * @param  ?Person  $person  Who will hold it; null for a visitor not on record yet, who has completed nothing.
     */
    public function waitsFor(Plan $plan, ?Person $person): bool
    {
        return $plan->first_term_course_id !== null && ($person === null || ! $this->completes($plan, $person));
    }

    /**
     * Start the first terms of a person's memberships that wait for a course they now complete, on a day: the
     * listener's call when a certification is granted to them. Only the memberships they hold start, so on a
     * household's plan another person's completion starts nothing.
     *
     * @param  Person  $person  The person granted a certification.
     * @param  string  $day  The day of the grant, `Y-m-d` in the organization's days.
     * @return int How many terms it started.
     *
     * @throws \RuntimeException When a start was refused, so the listener's job is tried again.
     */
    public function startCompleted(Person $person, string $day): int
    {
        $memberships = array_values(Membership::query()->where('person_id', $person->id)->orderBy('id')->get()->all());
        $started = 0;
        foreach ($this->terms->waitingOf($memberships) as $waiting) {
            if ($waiting->courseKey === null || ! ($this->students->completedAmong($waiting->courseKey, [$person->id])[$person->id] ?? false)) {
                continue;
            }
            $membership = Membership::query()->whereKey($waiting->membershipKey)->firstOrFail();
            $result = $this->start($membership, $day, MembershipWriter::CourseCompleted);
            if ($result instanceof Refusal) {
                throw new \RuntimeException("A first term could not be started at the course's completion: {$result->code->value}.");
            }
            $started += $result ? 1 : 0;
        }

        return $started;
    }

    /**
     * Start every first term that waits and is due on a day: the daily job's call. A term whose holder has
     * completed the course starts as completed, on the day or on the limit's day where that is earlier; any
     * other whose limit has run starts on the limit's day, whatever day the job runs. A start that is refused
     * is logged and the rest go on.
     *
     * @param  string  $today  The day the job runs for, `Y-m-d`.
     * @return int How many terms it started.
     */
    public function startDue(string $today): int
    {
        $all = $this->terms->allWaiting();
        $done = [];
        foreach (array_values(array_unique(array_filter(array_map(static fn (array $pair): ?int => $pair[1]->courseKey, $all), static fn (?int $key): bool => $key !== null))) as $courseKey) {
            $holders = [];
            foreach ($all as [$membership, $waiting]) {
                if ($waiting->courseKey === $courseKey) {
                    $holders[] = $membership->person_id;
                }
            }
            foreach ($this->students->completedAmong($courseKey, array_values(array_unique($holders))) as $personKey => $completed) {
                if ($completed) {
                    $done[$courseKey][$personKey] = true;
                }
            }
        }
        $started = 0;
        foreach ($all as [$membership, $waiting]) {
            $completed = $waiting->courseKey !== null && isset($done[$waiting->courseKey][$membership->person_id]);
            if (! $completed && $waiting->startsBy > $today) {
                continue;
            }
            $result = $completed
                ? $this->start($membership, min($today, $waiting->startsBy), MembershipWriter::CourseCompleted)
                : $this->start($membership, $waiting->startsBy, MembershipWriter::LimitReached);
            if ($result instanceof Refusal) {
                $this->log->warning('A first term that waited was not started', ['membershipId' => $membership->public_id, 'code' => $result->code->value]);

                continue;
            }
            $started += $result ? 1 : 0;
        }

        return $started;
    }

    /**
     * Cancel a membership, its first term started that day where it waits, so the member finishes the term they
     * paid for and nothing more is charged (MEM-9). One whose first term does not wait is canceled as any is.
     * Whatever the cancel refuses, the start is undone with it.
     *
     * @param  Membership  $membership  The membership; it is given the stored values after the change.
     * @param  ActedBy  $by  Who cancels it.
     * @return Membership|Refusal As {@see Memberships::cancel()} answers, or a refusal of the start: `inChargeElsewhere`,
     *                            or `unavailable` when another start of it holds it past the wait.
     */
    public function cancel(Membership $membership, ActedBy $by): Membership|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($membership, $by): Membership {
                $started = $this->start($membership, $this->days->today(), MembershipWriter::Payment);
                if ($started instanceof Refusal) {
                    throw new FirstTermRefused($started);
                }
                $canceled = $this->memberships->cancel($membership, $by);
                if ($canceled instanceof Refusal) {
                    throw new FirstTermRefused($canceled);
                }

                return $canceled;
            });
        } catch (FirstTermRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Start one membership's first term on a day, where it still waits.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $day  The day it starts, `Y-m-d`; brought to the first day of cover where earlier, and to the limit's day or today where later.
     * @param  MembershipWriter  $writer  What starts it: `courseCompleted`, `limitReached`, or `payment` for a cancel.
     * @return bool|Refusal Whether it was started: false where it does not wait, or the membership ends on or before
     *                      the start day, and nothing is written. A refusal
     *                      with code `inChargeElsewhere` for a membership the import source bills, or `unavailable`
     *                      when another start of it holds it past the wait; nothing is written.
     */
    public function start(Membership $membership, string $day, MembershipWriter $writer): bool|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($membership, $day, $writer): bool {
                if (! $this->locks->takeForTransaction(self::LOCK.'.'.$membership->id, self::LOCK_WAIT_SECONDS)) {
                    throw new FirstTermRefused(new Refusal(RefusalCode::Unavailable, 'This membership is being changed already. Try again shortly.', 'Another start of the membership\'s first term held it past the wait.'));
                }
                // Read again under the lock: an end or a cancel made meanwhile counts.
                $stored = Membership::query()->whereKey($membership->id)->first();
                $waiting = $stored === null ? null : ($this->terms->waitingOf([$stored])[$stored->id] ?? null);
                if ($stored === null || $waiting === null) {
                    return false;
                }
                $startsOn = min(max($day, $waiting->coverStartsOn()), $waiting->startsBy, $this->days->today());
                if ($stored->ends_on !== null && $stored->ends_on <= $startsOn) {
                    // An admin's end moves nothing: the membership ends on its day, and its term never starts.
                    return false;
                }
                $plan = $this->plans->on($membership, $startsOn);
                $paidThrough = $this->terms->lastDayFrom($plan, $startsOn);
                $billingDay = $this->billingDays->begin($membership, $startsOn);
                if ($billingDay instanceof Refusal) {
                    throw new FirstTermRefused($billingDay);
                }
                $correction = $this->memberships->correctPeriod($waiting->period, $paidThrough, $writer);
                if ($correction instanceof Refusal) {
                    throw new FirstTermRefused($correction);
                }
                $this->log->info('A first term that waited for a course started', ['membershipId' => $membership->public_id, 'startsOn' => $startsOn, 'paidThrough' => $paidThrough, 'startedBy' => $writer->value]);
                if ($writer !== MembershipWriter::Payment) {
                    $this->announce($membership, $startsOn, $paidThrough, $writer);
                }

                return true;
            });
        } catch (FirstTermRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Announce a start, inside its transaction.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $startsOn  The day it started.
     * @param  string  $paidThrough  The day it is now paid through.
     * @param  MembershipWriter  $writer  What started it.
     */
    private function announce(Membership $membership, string $startsOn, string $paidThrough, MembershipWriter $writer): void
    {
        $holder = Person::query()->whereKey($membership->person_id)->first();
        $this->hooks->announce(HookName::MembershipFirstTermStarted, [
            'membershipId' => $membership->public_id,
            'personId' => $holder?->public_id,
            'startsOn' => $startsOn,
            'paidThrough' => $paidThrough,
            'startedBy' => $writer->periodSource()->value,
        ]);
    }
}
