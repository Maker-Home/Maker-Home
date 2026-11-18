<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\InstructorPay\CorrectInstructorEarningRequest;
use App\Http\Resources\InstructorPay\InstructorEarning as Answer;
use App\Models\InstructorPay\InstructorEarning;
use App\Services\InstructorPay\InstructorEarningAnswers;
use App\Services\InstructorPay\InstructorEarnings;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Set what an instructor is owed for a class (docs/design.md INS-5, P7): the figure given is what the
 * instructor is to have for the class in all, with the treasurer's reason. The class is worked out
 * again first, then one correction line is written for the difference between the figure and what the
 * instructor's lines of the class total, of nothing where the figure is the total, naming the line the
 * path names, and is approved as it is made, with the instructor's lines of nothing for the class that
 * wait. Nothing is changed of the line corrected. From then on the figure stands: where a fact changes
 * afterwards that moves the figure the system works out, a line of nothing that says what changed waits
 * for the treasurer, and nothing is added to the amount. The treasurer sets their own lines as anyone's.
 */
final readonly class CorrectInstructorEarning
{
    /**
     * @param  InstructorEarnings  $earnings  Records the correction.
     * @param  InstructorEarningAnswers  $answers  The answer.
     * @param  PersonRecords  $people  The caller.
     */
    public function __construct(
        private InstructorEarnings $earnings,
        private InstructorEarningAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * Correct it.
     *
     * @param  CorrectInstructorEarningRequest  $request  The figure and the reason.
     * @param  InstructorEarning  $instructorEarningId  The line the path names.
     * @return Answer|Refusal The correction, or a refusal: `malformed` naming `amount.amount` for a figure
     *                        below nothing, or naming `amount.currency` for a figure in another currency
     *                        than the line's; `notFound` for a caller who is not a person on record.
     */
    public function __invoke(CorrectInstructorEarningRequest $request, InstructorEarning $instructorEarningId): Answer|Refusal
    {
        $amount = $request->amount();
        if ($amount->currency !== $instructorEarningId->currency) {
            return StandardRefusals::malformed(['amount.currency' => "The line is in {$instructorEarningId->currency}."]);
        }
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = $signedIn === null ? null : $this->people->find($signedIn->value);
        if ($by === null) {
            return StandardRefusals::notFound();
        }

        return $this->answers->one($this->earnings->correct($instructorEarningId, $amount, $request->reason(), $by));
    }
}
