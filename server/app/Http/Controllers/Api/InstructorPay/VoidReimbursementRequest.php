<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Requests\InstructorPay\VoidReimbursementRequestRequest;
use App\Http\Resources\InstructorPay\ReimbursementRequest;
use App\Models\InstructorPay\ReimbursementRequest as ReimbursementRequestRecord;
use App\Services\InstructorPay\ReimbursementRequestAnswers;
use App\Services\InstructorPay\ReimbursementRequests;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Void an approval of a reimbursement request made by mistake (docs/design.md INS-11), with a reason the
 * instructor is told, while its line is not paid. The void writes a second `reimbursement` line for the
 * negated amount, naming the request's line, approved as it is written, so the two net to nothing and nothing
 * is edited or removed (P7); the request reads voided. A request whose line is on a payment that stands is not
 * voided: the payment is voided first. A voided request is not asked again under its id. An integration key
 * given the permission voids one, and the line names the key (API-22). A repeat with the same key answers the
 * first void.
 */
final readonly class VoidReimbursementRequest
{
    /**
     * @param  ReimbursementRequests  $requests  Voids it.
     * @param  ReimbursementRequestAnswers  $answers  The answer.
     * @param  ActedByCaller  $actors  Who voids it: the person signed in, or an integration key.
     */
    public function __construct(
        private ReimbursementRequests $requests,
        private ReimbursementRequestAnswers $answers,
        private ActedByCaller $actors,
    ) {}

    /**
     * Void it.
     *
     * @param  VoidReimbursementRequestRequest  $request  Why.
     * @param  ReimbursementRequestRecord  $reimbursementRequestId  The request the path names.
     * @return ReimbursementRequest|Refusal A refusal: `noCredential` for a caller who is neither a person on
     *                                      record nor an integration key; `reimbursementRequestEnded` for a
     *                                      request not approved, or voided already; `earningNotPayable` where
     *                                      its line is on a payment that stands.
     */
    public function __invoke(VoidReimbursementRequestRequest $request, ReimbursementRequestRecord $reimbursementRequestId): ReimbursementRequest|Refusal
    {
        $by = $this->actors->signedIn(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $voided = $this->requests->void($reimbursementRequestId, $request->reason(), $by);

        return $voided instanceof Refusal ? $voided : $this->answers->one($voided);
    }
}
