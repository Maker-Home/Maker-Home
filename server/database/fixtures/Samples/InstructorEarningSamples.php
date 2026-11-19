<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Models\Events\Event;
use App\Models\Events\EventInstructor;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningApproval;
use App\Services\InstructorPay\InstructorEarnings;
use App\Support\ActedBy;

/**
 * What the instructors of the sample classes earned (docs/design.md INS-4, INS-5): the class whose
 * attendance the attendance chapter submits got its lines by the same path a submission takes, so this
 * chapter only approves the first line of that class, as the sample admin, so the page of instructor pay
 * shows one approved. It runs after the attendance and the class times chapters. It touches no line of
 * another class, whatever is on record, and where that first line is approved already it approves
 * nothing, so a second load adds nothing.
 */
final readonly class InstructorEarningSamples implements SampleChapter
{
    /** The sample member who teaches the class whose attendance is submitted, as the attendance chapter names them. */
    private const int TEACHER = 0;

    /**
     * @param  InstructorEarnings  $earnings  Records the approval.
     */
    public function __construct(private InstructorEarnings $earnings) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'instructorEarnings';
    }

    /**
     * What it holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'what the instructors earned, one line approved';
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
     * Approve the first line of the set's own submitted class, where it is not approved yet.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $teacher = $context->people[self::TEACHER] ?? null;
        if ($teacher === null) {
            return 0;
        }
        $taught = (new EventInstructor)->newQuery()->where('person_id', $teacher->id)->select('event_id');
        $class = (new Event)->newQuery()->whereIn('id', $taught)->whereNotNull('attendance_submitted_at')->orderByDesc('id')->first();
        $first = $class instanceof Event ? (new InstructorEarning)->newQuery()->where('event_id', $class->id)->orderBy('id')->first() : null;
        if (! $first instanceof InstructorEarning || (new InstructorEarningApproval)->newQuery()->where('instructor_earning_id', $first->id)->exists()) {
            return 0;
        }
        $this->earnings->approve($first, ActedBy::person($context->admin()));

        return 1;
    }
}
