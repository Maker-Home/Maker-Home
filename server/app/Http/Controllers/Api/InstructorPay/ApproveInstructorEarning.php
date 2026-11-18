<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Contracts\People\PersonRecords;
use App\Http\Resources\InstructorPay\InstructorEarning as Answer;
use App\Models\InstructorPay\InstructorEarning;
use App\Services\InstructorPay\InstructorEarningAnswers;
use App\Services\InstructorPay\InstructorEarnings;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Approve a line of what an instructor earned (docs/design.md INS-5): the treasurer's review, after which
 * it leaves the queue of instructor pay. An approval of a line approved already changes nothing and answers
 * the line as it stands. The treasurer approves their own lines as anyone's.
 */
final readonly class ApproveInstructorEarning
{
    /**
     * @param  InstructorEarnings  $earnings  Records the approval.
     * @param  InstructorEarningAnswers  $answers  The answer.
     * @param  PersonRecords  $people  The caller.
     */
    public function __construct(
        private InstructorEarnings $earnings,
        private InstructorEarningAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * Approve it.
     *
     * @param  Request  $request  The call, which carries nothing.
     * @param  InstructorEarning  $instructorEarningId  The line the path names.
     * @return Answer|Refusal A refusal with code `notFound` for a caller who is not a person on record.
     */
    public function __invoke(Request $request, InstructorEarning $instructorEarningId): Answer|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = $signedIn === null ? null : $this->people->find($signedIn->value);
        if ($by === null) {
            return StandardRefusals::notFound();
        }

        return $this->answers->one($this->earnings->approve($instructorEarningId, $by));
    }
}
