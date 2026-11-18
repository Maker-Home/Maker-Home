<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningApproval;
use App\Services\InstructorPay\InstructorEarnings;

/**
 * What the instructors of the sample classes earned (docs/design.md INS-4, INS-5): the class whose
 * attendance the attendance chapter submits got its lines by the same path a submission takes, so this
 * chapter only approves one of them, as the sample admin, so the treasurer's queue holds a line that waits
 * and the page of instructor pay shows one approved. It runs after the attendance and the class times
 * chapters. Where any line is approved already, it approves nothing, so a second load adds nothing.
 */
final readonly class InstructorEarningSamples implements SampleChapter
{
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
     * Approve the first line, where none is approved yet.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        if ((new InstructorEarningApproval)->newQuery()->exists()) {
            return 0;
        }
        $first = (new InstructorEarning)->newQuery()->orderBy('id')->first();
        if (! $first instanceof InstructorEarning) {
            return 0;
        }
        $this->earnings->approve($first, $context->admin());

        return 1;
    }
}
