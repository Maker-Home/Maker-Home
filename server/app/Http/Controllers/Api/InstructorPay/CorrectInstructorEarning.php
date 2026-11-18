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
 * Change what an instructor is owed for a class (docs/design.md INS-5, P7): a correction line, for the
 * amount given with its sign and the treasurer's reason, which names the line the path names and is
 * approved as it is made. Nothing is changed of the line corrected. Working the class out again later
 * never undoes it. The treasurer changes their own lines as anyone's.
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
     * @param  CorrectInstructorEarningRequest  $request  The amount and the reason.
     * @param  InstructorEarning  $instructorEarningId  The line the path names.
     * @return Answer|Refusal The correction, or a refusal: `malformed` naming `amount.amount` for nothing,
     *                        or naming `amount.currency` for an
     *                        amount in another currency than the line's; `notFound` for a caller who is
     *                        not a person on record.
     */
    public function __invoke(CorrectInstructorEarningRequest $request, InstructorEarning $instructorEarningId): Answer|Refusal
    {
        $amount = $request->amount();
        if ($amount->amount === 0) {
            return StandardRefusals::malformed(['amount.amount' => 'A change of nothing changes nothing.']);
        }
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
