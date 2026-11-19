<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\Ledger\LedgerOutsideMethod;
use App\Models\Events\Event;
use App\Models\Events\EventInstructor;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningApproval;
use App\Models\InstructorPay\InstructorPaymentLine;
use App\Models\People\Person;
use App\Services\InstructorPay\InstructorEarnings;
use App\Services\InstructorPay\InstructorPayments;
use App\Support\ActedBy;
use App\Support\Refusal;

/**
 * What the instructors of the sample classes were paid (docs/design.md INS-6), so the page of instructor
 * pay shows each status: the first line of the set's own submitted class, which the earnings chapter
 * approved, is paid by transfer; and of another sample instructor's lines, the first two are approved and
 * the first of them is paid by check, so the second stays approved and owed, and any later line of theirs
 * waits. Each is recorded as the sample admin. It runs after the earnings chapter, and touches only the
 * lines of sample people's classes. A line paid already is left as it is, so a second load adds nothing.
 */
final readonly class InstructorPaymentSamples implements SampleChapter
{
    /** The sample member who teaches the class whose attendance is submitted, as the attendance chapter names them. */
    private const int TEACHER = 0;

    /**
     * @param  InstructorEarnings  $earnings  Approves the lines.
     * @param  InstructorPayments  $payments  Records the payments.
     */
    public function __construct(
        private InstructorEarnings $earnings,
        private InstructorPayments $payments,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'instructorPayments';
    }

    /**
     * What it holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'what the instructors were paid, by check and by transfer';
    }

    /**
     * Nothing is made at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Nothing is done through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * Pay the first line of the set's own class by transfer, and the first line of another sample
     * instructor by check, with their second line approved, each where it was never paid.
     *
     * @param  SampleContext  $context  The load.
     *
     * @throws \LogicException When a payment is refused, which the lines chosen never are.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $teacher = $context->people[self::TEACHER] ?? null;
        if ($teacher === null) {
            return 0;
        }
        $made = 0;
        $taught = (new EventInstructor)->newQuery()->where('person_id', $teacher->id)->select('event_id');
        $class = (new Event)->newQuery()->whereIn('id', $taught)->whereNotNull('attendance_submitted_at')->orderByDesc('id')->first();
        $first = $class instanceof Event ? (new InstructorEarning)->newQuery()->where('event_id', $class->id)->orderBy('id')->first() : null;
        if ($first instanceof InstructorEarning && $this->neverPaid($first) && (new InstructorEarningApproval)->newQuery()->where('instructor_earning_id', $first->id)->exists()) {
            $this->pay($teacher, [$first], LedgerOutsideMethod::Transfer, 'TR-20417', $context);
            $made++;
        }
        $others = array_values(array_filter($context->people, static fn (Person $person): bool => $person->id !== $teacher->id));
        $lines = (new InstructorEarning)->newQuery()->whereIn('person_id', array_map(static fn (Person $person): int => $person->id, $others))->where('amount', '>', 0)->orderBy('id')->get()->all();
        $instructor = $lines === [] ? null : $lines[0]->person_id;
        $theirs = array_values(array_filter($lines, static fn (InstructorEarning $line): bool => $line->person_id === $instructor));
        if (count($theirs) < 2 || ! $this->neverPaid($theirs[0])) {
            return $made;
        }
        $person = array_values(array_filter($others, static fn (Person $other): bool => $other->id === $instructor))[0];
        foreach ([$theirs[0], $theirs[1]] as $line) {
            $this->earnings->approve($line, ActedBy::person($context->admin()));
        }
        $this->pay($person, [$theirs[0]], LedgerOutsideMethod::Check, '1042', $context);

        return $made + 1;
    }

    /**
     * Whether a line was never on a payment.
     *
     * @param  InstructorEarning  $line  The line.
     */
    private function neverPaid(InstructorEarning $line): bool
    {
        return ! (new InstructorPaymentLine)->newQuery()->where('instructor_earning_id', $line->id)->exists();
    }

    /**
     * Record a payment as the sample admin, today.
     *
     * @param  Person  $instructor  Whom it was paid to.
     * @param  list<InstructorEarning>  $lines  The approved lines it covers.
     * @param  LedgerOutsideMethod  $method  How it was paid.
     * @param  string  $reference  Its reference.
     * @param  SampleContext  $context  The load.
     *
     * @throws \LogicException When the payment is refused.
     */
    private function pay(Person $instructor, array $lines, LedgerOutsideMethod $method, string $reference, SampleContext $context): void
    {
        $paid = $this->payments->record($instructor, array_map(static fn (InstructorEarning $line): string => $line->public_id, $lines), $method, $reference, $context->today(), null, ActedBy::person($context->admin()));
        if ($paid instanceof Refusal) {
            throw new \LogicException('A sample payment of approved lines is recorded: '.$paid->devMessage);
        }
    }
}
