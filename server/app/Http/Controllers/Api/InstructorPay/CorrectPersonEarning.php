<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Enums\InstructorPay\PersonEarningType;
use App\Http\Requests\InstructorPay\CorrectPersonEarningRequest;
use App\Http\Resources\InstructorPay\PersonEarning as PersonEarningResource;
use App\Models\InstructorPay\PersonEarning;
use App\Services\InstructorPay\PersonEarningResources;
use App\Services\InstructorPay\PersonEarnings;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Set what an instructor is owed for a session (docs/design.md INS-5, P7): the figure given is what the
 * instructor is to have for the session in all, with the treasurer's reason. The session is worked out
 * again first, then one correction line is written for the difference between the figure and what the
 * instructor's lines of the session total, of nothing where the figure is the total, naming the line the
 * path names, and is approved as it is made, with every line of the instructor's for the session that
 * waits. Nothing is changed of the line corrected. From then on the figure stands: where a fact changes
 * afterwards that moves the figure the system works out, a line of nothing that says what changed waits
 * for the treasurer, and nothing is added to the amount. The treasurer sets their own lines as anyone's. An
 * integration key given the permission sets as the treasurer does, a line that pays its maker among them,
 * and the correction and its approvals name the key as who made them (API-22). Until the migrations that
 * keep the key have run, a key is refused as unavailable.
 */
final readonly class CorrectPersonEarning
{
    /**
     * @param  PersonEarnings  $earnings  Records the correction.
     * @param  PersonEarningResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who acts: the person signed in, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the records the act writes keep the key yet.
     */
    public function __construct(
        private PersonEarnings $earnings,
        private PersonEarningResources $resources,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Correct it.
     *
     * @param  CorrectPersonEarningRequest  $request  The figure and the reason.
     * @param  PersonEarning  $personEarningId  The line the path names.
     * @return PersonEarningResource|Refusal The correction, or a refusal: `invalidArgument` naming `personEarningId` for a
     *                                       reimbursement line, which is voided and never corrected (PAY-76); `invalidArgument` naming `amount.amount` for a figure
     *                                       below nothing, or naming `amount.currency` for a figure in another currency
     *                                       than the line's; `noCredential` for a caller who is neither a person on record
     *                                       nor an integration key; `unavailable` for a key while the update that keeps it has not run.
     */
    public function __invoke(CorrectPersonEarningRequest $request, PersonEarning $personEarningId): PersonEarningResource|Refusal
    {
        if ($personEarningId->type === PersonEarningType::Reimbursement) {
            return StandardRefusals::invalidArgument(['personEarningId' => 'A reimbursement is voided, not corrected.'], 'The line is a reimbursement, which a figure for pay never corrects (PAY-76).');
        }
        $amount = $request->amount();
        if ($amount->currency !== $personEarningId->currency) {
            return StandardRefusals::invalidArgument(['amount.currency' => "The line is in {$personEarningId->currency}."]);
        }
        $by = $this->actors->signedIn(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'change instructor pay', ['person_earnings.made_by_integration_key_id', 'person_earning_approvals.approved_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }

        return $this->resources->one($this->earnings->correct($personEarningId, $amount, $request->reason(), $by));
    }
}
