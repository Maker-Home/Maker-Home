<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\HookAnnouncer;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\NamedLock;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\Programs\ProgramStudents;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\MembershipWriter;
use App\Jobs\Memberships\StartFirstTermsOfPlan;
use App\Models\Ledger\Invoice;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Billing\BillingDays;
use App\Support\ActedBy;
use App\Support\Audit\RecordGone;
use App\Support\Memberships\CanceledBeforeStart;
use App\Support\Memberships\FirstTermRefused;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * The start of a first term that waited for a program (docs/design.md MEM-24, MEM-6, PAY-33): the one writer
 * of it. A start is two records written once, in one transaction: a correction that ends the open span on the
 * start day plus one term less a day, recorded by what started it, and the account's billing day begun from
 * the start day ({@see BillingDays::begin()}). From then on the membership reads as any other: paid through
 * that day, its next term due the day after, on that billing day.
 *
 * Two things start it, each announcing `membership.firstTermStarted`, which tells the payer: the holder's
 * completion of the plan's program, which the core listener of `certification.granted` brings with the day of the
 * grant ({@see startCompleted()}); and the daily job, which starts each term whose limit has run on the limit's
 * day, and any whose completion the listener missed on the day it runs, and with no limit set starts only those
 * ({@see startDue()}). A plan whose program is cleared during the wait counts as completed: the change of the plan
 * pushes the start of its waiting terms that day ({@see startCourseless()}), and the daily job starts any it missed. The payer's cancel during the wait starts nothing: the membership ends at once and the
 * first term's payment goes back whole ({@see cancel()}).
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
     * @param  MembershipRepository  $memberships  Writes the correction and the cancel.
     * @param  BillingDays  $billingDays  Begins the account's billing day.
     * @param  ProgramStudents  $students  Who has completed a program.
     * @param  HookAnnouncer  $hooks  Announces the start.
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @param  LoggerInterface  $log  The log.
     * @param  MembershipPlans  $plans  The plan a term is on.
     * @param  FirstTermGiveBacks  $giveBacks  Gives the first term's payment back whole at a cancel while it waits.
     * @param  MembershipAnnouncements  $announcements  Announces the membership's start, once, with its term's.
     * @param  HouseholdRepository  $households  The people with a place on a household's plan, each told of the start.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private FirstTerms $terms,
        private MembershipRepository $memberships,
        private BillingDays $billingDays,
        private ProgramStudents $students,
        private HookAnnouncer $hooks,
        private MembershipDays $days,
        private LoggerInterface $log,
        private MembershipPlans $plans,
        private FirstTermGiveBacks $giveBacks,
        private MembershipAnnouncements $announcements,
        private HouseholdRepository $households,
    ) {}

    /**
     * Whether a person has completed the program a plan's first term starts after, counting now, as the one
     * function that says who completed a program answers it (EVT-1). False for a plan that names none.
     *
     * @param  Plan  $plan  The plan.
     * @param  Person  $person  The person.
     */
    public function completes(Plan $plan, Person $person): bool
    {
        return $plan->first_term_program_id !== null && ($this->students->listCompleted($plan->first_term_program_id, [$person->id])[$person->id] ?? false);
    }

    /**
     * Whether the first term of a plan waits for its program, for a person who will hold it: the plan names a
     * program and the person, where one is on record, has not completed it.
     *
     * @param  Plan  $plan  The plan.
     * @param  ?Person  $person  Who will hold it; null for a visitor not on record yet, who has completed nothing.
     */
    public function waitsFor(Plan $plan, ?Person $person): bool
    {
        return $plan->first_term_program_id !== null && ($person === null || ! $this->completes($plan, $person));
    }

    /**
     * Start the first terms of a person's memberships that wait for a program they now complete, on a day: the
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
            if ($waiting->programKey === null || ! ($this->students->listCompleted($waiting->programKey, [$person->id])[$person->id] ?? false)) {
                continue;
            }
            $membership = Membership::query()->whereKey($waiting->membershipKey)->firstOrFail();
            $result = $this->start($membership, $day, MembershipWriter::ProgramCompleted);
            if ($result instanceof Refusal) {
                throw new \RuntimeException("A first term could not be started at the program's completion: {$result->code->value}.");
            }
            $started += $result ? 1 : 0;
        }

        return $started;
    }

    /**
     * Start every first term that waits and is due on a day: the daily job's call. A term whose holder has
     * completed the program, or whose plan names none, starts as completed; any other whose limit has run starts
     * as the limit's. Each starts on the day the job finds it due, never earlier, so a limit set or lowered later
     * starts no term in the past. A start that is refused is logged and the rest go on.
     *
     * @param  string  $today  The day the job runs for, `Y-m-d`.
     * @return int How many terms it started.
     */
    public function startDue(string $today): int
    {
        $all = $this->terms->allWaiting();
        $done = [];
        foreach (array_values(array_unique(array_filter(array_map(static fn (array $pair): ?int => $pair[1]->programKey, $all), static fn (?int $key): bool => $key !== null))) as $programKey) {
            $holders = [];
            foreach ($all as [$membership, $waiting]) {
                if ($waiting->programKey === $programKey) {
                    $holders[] = $membership->person_id;
                }
            }
            foreach ($this->students->listCompleted($programKey, array_values(array_unique($holders))) as $personKey => $completed) {
                if ($completed) {
                    $done[$programKey][$personKey] = true;
                }
            }
        }
        $started = 0;
        foreach ($all as [$membership, $waiting]) {
            // A plan that names no program now, its program cleared during the wait, counts as completed (MEM-24).
            $completed = $waiting->programKey === null || isset($done[$waiting->programKey][$membership->person_id]);
            if (! $completed && ($waiting->startsBy === null || $waiting->startsBy > $today)) {
                // With no limit set, a term waits for the program alone.
                continue;
            }
            // The day the job finds it due, never earlier: a limit set or lowered later starts no term in the past.
            $result = $this->start($membership, $today, $completed ? MembershipWriter::ProgramCompleted : MembershipWriter::LimitReached);
            if ($result instanceof Refusal) {
                $this->log->warning('A first term that waited was not started', ['membershipId' => $membership->public_id, 'code' => $result->code->value]);

                continue;
            }
            $started += $result ? 1 : 0;
        }

        return $started;
    }

    /**
     * Start, on a day, the first terms that wait on a plan whose program was just cleared: a plan that names no
     * program counts as completed (MEM-24). The change of the plan pushes it for the day it clears the program
     * ({@see StartFirstTermsOfPlan}); the daily job starts any it missed. A start that is refused is logged and the rest go on.
     *
     * @param  string  $planId  The plan's public id; nothing is started where it names a program again, or is gone.
     * @param  string  $day  The day it was cleared, `Y-m-d`.
     * @return int How many terms it started.
     */
    public function startCourseless(string $planId, string $day): int
    {
        $plan = Plan::query()->where('public_id', $planId)->first();
        if ($plan === null || $plan->first_term_program_id !== null) {
            return 0;
        }
        $started = 0;
        foreach ($this->terms->allWaiting() as [$membership, $waiting]) {
            if ($waiting->programKey !== null || $this->plans->on($membership, $day)->id !== $plan->id) {
                continue;
            }
            $result = $this->start($membership, $day, MembershipWriter::ProgramCompleted);
            if ($result instanceof Refusal) {
                $this->log->warning('A first term whose plan names no program was not started', ['membershipId' => $membership->public_id, 'code' => $result->code->value]);

                continue;
            }
            $started += $result ? 1 : 0;
        }

        return $started;
    }

    /**
     * Cancel a membership. One whose first term waits for a program ends at once, yesterday its last day, and
     * the first term's payment goes back whole to the way it was paid, credit only where it cannot go back
     * there ({@see FirstTermGiveBacks}); nothing else is written (MEM-24, MEM-9). One whose first term does
     * not wait is canceled as any is. A cancel at once sent again once it has come is answered with the
     * membership as it stands, and nothing is written.
     *
     * @param  Membership  $membership  The membership; it is given the stored values after the change.
     * @param  ActedBy  $by  Who cancels it.
     * @return Membership|CanceledBeforeStart|Refusal As {@see MembershipRepository::cancel()} answers; for one that waits, the
     *                                                membership ended with what went back and what became credit, or as
     *                                                {@see MembershipRepository::cancelBeforeStart()} refuses; `refundUnderWay` while a refund of its first term is going
     *                                                through; `paymentDisputed`, or `unavailable` for a payment company that can't be
     *                                                reached now, as the give-back refuses; `unavailable` when a start of its first
     *                                                term holds it past the wait, or for one that waits with no line on the ledger.
     */
    public function cancel(Membership $membership, ActedBy $by): Membership|CanceledBeforeStart|Refusal
    {
        $stored = Membership::query()->whereKey($membership->id)->firstOrFail();
        $waiting = $this->terms->waitingOf([$stored])[$stored->id] ?? null;
        if ($waiting === null && ! self::canceledBeforeStart($stored, $this->days->today())) {
            return $this->memberships->cancel($membership, $by);
        }
        $line = $waiting === null ? null : $this->giveBacks->lineOf($stored, $waiting);
        if ($waiting !== null && $line === null) {
            $this->log->error('A first term that waits has no line on the ledger, so its cancel is refused', ['membershipId' => $stored->public_id]);

            return new Refusal(RefusalCode::Unavailable, 'This membership can\'t be canceled right now. Ask an admin.', 'Its first term waits, and no line of the ledger pays for it, so nothing can be given back (MEM-24).');
        }

        try {
            return $this->connections->connection()->transaction(function () use ($membership, $line, $by): Membership|CanceledBeforeStart {
                // The ledger's locks first, then the start's own lock, so a start and the cancel take turns.
                if ($line !== null) {
                    $this->giveBacks->lock($line);
                }
                $this->lockStart($membership);
                $stored = Membership::query()->whereKey($membership->id)->firstOrFail();
                if (self::canceledBeforeStart($stored, $this->days->today())) {
                    // Sent again once it was done: the membership as it stands, and nothing is written.
                    $membership->setRawAttributes($stored->getAttributes(), true);

                    return $stored;
                }
                if ($line === null || ($this->terms->waitingOf([$stored])[$stored->id] ?? null) === null) {
                    // It started meanwhile: canceled as any is.
                    $canceled = $this->memberships->cancel($membership, $by);
                    if ($canceled instanceof Refusal) {
                        throw new FirstTermRefused($canceled);
                    }

                    return $canceled;
                }
                $given = $this->giveBacks->giveBack($stored, $line, $by);
                $ended = $this->memberships->cancelBeforeStart($membership, FirstTermGiveBacks::REASON, $by);
                if ($ended instanceof Refusal) {
                    throw new FirstTermRefused($ended);
                }
                $currency = (string) Invoice::query()->whereKey($line->invoice_id)->value('currency');

                return new CanceledBeforeStart($ended, new Money($given['refunded'], $currency), new Money($given['credited'], $currency));
            });
        } catch (FirstTermRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Whether a membership was canceled while its first term waited and has ended so: its end's reason says so
     * and its last day has passed.
     *
     * @param  Membership  $membership  The membership as stored.
     * @param  string  $today  Today, `Y-m-d`.
     */
    private static function canceledBeforeStart(Membership $membership, string $today): bool
    {
        return $membership->end_reason === FirstTermGiveBacks::REASON && $membership->ends_on !== null && $membership->ends_on < $today;
    }

    /**
     * Take a membership's start lock for the transaction, so a start and a cancel of it take turns.
     *
     * @param  Membership  $membership  The membership.
     *
     * @throws FirstTermRefused With `unavailable` when another holds it past the wait.
     */
    private function lockStart(Membership $membership): void
    {
        if (! $this->locks->acquireForTransaction(self::LOCK.'.'.$membership->id, self::LOCK_WAIT_SECONDS)) {
            throw new FirstTermRefused(new Refusal(RefusalCode::Unavailable, 'This membership is being changed already. Try again shortly.', 'A start of the membership\'s first term held it past the wait.'));
        }
    }

    /**
     * Take the ledger locks a cancel of a membership whose first term waits takes before anything else, in the
     * ledger's one order: those of the payers of the first term's line, then the start's own lock. What the check of
     * the cancel's `If-Match` takes first (docs/design.md API-26); nothing for a membership whose first term does not wait.
     *
     * @param  Membership  $membership  The membership the path names.
     *
     * @throws RecordGone When a payer of the line was merged into another person meanwhile.
     */
    public function holdToCancel(Membership $membership): void
    {
        $waiting = $this->terms->waitingOf([$membership])[$membership->id] ?? null;
        $line = $waiting === null ? null : $this->giveBacks->lineOf($membership, $waiting);
        if ($line === null) {
            return;
        }

        try {
            $this->giveBacks->lock($line);
        } catch (FirstTermRefused) {
            throw new RecordGone('A payer of the first term was merged into another person while the cancel was on its way.');
        }
        // Then the start's own lock, before the membership's row, the order a start takes them in.
        if (! $this->locks->acquireForTransaction(self::LOCK.'.'.$membership->id, self::LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('A start of the membership\'s first term held it past the wait.');
        }
    }

    /**
     * Start one membership's first term on a day, where it still waits.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $day  The day it starts, `Y-m-d`; brought to the first day of cover where earlier, and to today where later.
     * @param  MembershipWriter  $writer  What starts it: `programCompleted` or `limitReached`.
     * @return bool|Refusal Whether it was started: false where it does not wait, or the membership ends on or before
     *                      the start day, and nothing is written. A refusal
     *                      with code `inChargeElsewhere` for a membership the import source bills, or `unavailable`
     *                      when another start of it holds it past the wait; nothing is written.
     */
    public function start(Membership $membership, string $day, MembershipWriter $writer): bool|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($membership, $day, $writer): bool {
                if (! $this->locks->acquireForTransaction(self::LOCK.'.'.$membership->id, self::LOCK_WAIT_SECONDS)) {
                    throw new FirstTermRefused(new Refusal(RefusalCode::Unavailable, 'This membership is being changed already. Try again shortly.', 'Another start of the membership\'s first term held it past the wait.'));
                }
                // Read again under the lock: an end or a cancel made meanwhile counts.
                $stored = Membership::query()->whereKey($membership->id)->first();
                $waiting = $stored === null ? null : ($this->terms->waitingOf([$stored])[$stored->id] ?? null);
                if ($stored === null || $waiting === null) {
                    return false;
                }
                $startsOn = min(max($day, $waiting->coverStartsOn()), $this->days->today());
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
                $this->log->info('A first term that waited for a program started', ['membershipId' => $membership->public_id, 'startsOn' => $startsOn, 'paidThrough' => $paidThrough, 'startedBy' => $writer->value]);
                $this->announce($membership, $startsOn, $paidThrough, $writer);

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
        if ($holder !== null) {
            // The membership stood pending while its first term waited, so it starts now (MEM-24).
            $this->announcements->announceStart($membership, $startsOn, $holder);
        }
        // So does it for each other person with a place on its plan, each once for their place.
        $household = $membership->household_id === null ? null : Household::query()->whereKey($membership->household_id)->first();
        foreach ($household === null ? [] : $this->households->getPeopleOnDate($household, $this->days->today()) as $person) {
            $place = $person->id === $membership->person_id ? null : $this->households->findMember($person);
            if ($place !== null) {
                $this->announcements->announceOnce($membership, HookName::MembershipStarted, $startsOn, 'place:'.$place->public_id, $person);
            }
        }
        $this->hooks->announce(HookName::MembershipFirstTermStarted, [
            'membershipId' => $membership->public_id,
            'personId' => $holder?->public_id,
            'startsOn' => $startsOn,
            'paidThrough' => $paidThrough,
            'startedBy' => $writer->periodSource()->value,
        ]);
    }
}
