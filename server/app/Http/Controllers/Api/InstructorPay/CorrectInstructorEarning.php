<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Enums\InstructorPay\InstructorEarningType;
use App\Http\Requests\InstructorPay\CorrectInstructorEarningRequest;
use App\Http\Resources\InstructorPay\InstructorEarning as Answer;
use App\Models\InstructorPay\InstructorEarning;
use App\Services\InstructorPay\InstructorEarningAnswers;
use App\Services\InstructorPay\InstructorEarnings;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Set what an instructor is owed for a class (docs/design.md INS-5, P7): the figure given is what the
 * instructor is to have for the class in all, with the treasurer's reason. The class is worked out
 * again first, then one correction line is written for the difference between the figure and what the
 * instructor's lines of the class total, of nothing where the figure is the total, naming the line the
 * path names, and is approved as it is made, with every line of the instructor's for the class that
 * waits. Nothing is changed of the line corrected. From then on the figure stands: where a fact changes
 * afterwards that moves the figure the system works out, a line of nothing that says what changed waits
 * for the treasurer, and nothing is added to the amount. The treasurer sets their own lines as anyone's. An
 * integration key given the permission sets as the treasurer does, a line that pays its maker among them,
 * and the correction and its approvals name the key as who made them (API-22). Until the migrations that
 * keep the key have run, a key is refused as unavailable.
 */
final readonly class CorrectInstructorEarning
{
    /**
     * @param  InstructorEarnings  $earnings  Records the correction.
     * @param  InstructorEarningAnswers  $answers  The answer.
     * @param  ActedByCaller  $actors  Who acts: the person signed in, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the records the act writes keep the key yet.
     */
    public function __construct(
        private InstructorEarnings $earnings,
        private InstructorEarningAnswers $answers,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Correct it.
     *
     * @param  CorrectInstructorEarningRequest  $request  The figure and the reason.
     * @param  InstructorEarning  $instructorEarningId  The line the path names.
     * @return Answer|Refusal The correction, or a refusal: `malformed` naming `instructorEarningId` for a
     *                        reimbursement line, which is voided and never corrected (PAY-76); `malformed` naming `amount.amount` for a figure
     *                        below nothing, or naming `amount.currency` for a figure in another currency
     *                        than the line's; `noCredential` for a caller who is neither a person on record
     *                        nor an integration key; `unavailable` for a key while the update that keeps it has not run.
     */
    public function __invoke(CorrectInstructorEarningRequest $request, InstructorEarning $instructorEarningId): Answer|Refusal
    {
        if ($instructorEarningId->type === InstructorEarningType::Reimbursement) {
            return StandardRefusals::malformed(['instructorEarningId' => 'A reimbursement is voided, not corrected.'], 'The line is a reimbursement, which a figure for pay never corrects (PAY-76).');
        }
        $amount = $request->amount();
        if ($amount->currency !== $instructorEarningId->currency) {
            return StandardRefusals::malformed(['amount.currency' => "The line is in {$instructorEarningId->currency}."]);
        }
        $by = $this->actors->signedIn(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'change instructor pay', ['instructor_earnings.made_by_integration_key_id', 'instructor_earning_approvals.approved_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }

        return $this->answers->one($this->earnings->correct($instructorEarningId, $amount, $request->reason(), $by));
    }
}
