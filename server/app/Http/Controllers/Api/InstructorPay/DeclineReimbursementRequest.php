<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Requests\InstructorPay\DeclineReimbursementRequestRequest;
use App\Http\Resources\InstructorPay\ReimbursementRequest;
use App\Models\InstructorPay\ReimbursementRequest as ReimbursementRequestRecord;
use App\Services\InstructorPay\ReimbursementRequestAnswers;
use App\Services\InstructorPay\ReimbursementRequests;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Decline a reimbursement request (docs/design.md INS-10), with a reason the instructor is told. Nothing is
 * owed. An integration key given the permission declines one, and the request names the key (API-22).
 */
final readonly class DeclineReimbursementRequest
{
    /**
     * @param  ReimbursementRequests  $requests  Declines it.
     * @param  ReimbursementRequestAnswers  $answers  The answer.
     * @param  ActedByCaller  $actors  Who declines it: the person signed in, or an integration key.
     */
    public function __construct(
        private ReimbursementRequests $requests,
        private ReimbursementRequestAnswers $answers,
        private ActedByCaller $actors,
    ) {}

    /**
     * Decline it.
     *
     * @param  DeclineReimbursementRequestRequest  $request  Why.
     * @param  ReimbursementRequestRecord  $reimbursementRequestId  The request the path names.
     * @return ReimbursementRequest|Refusal A refusal: `noCredential` for a caller who is neither a person on
     *                                      record nor an integration key; `reimbursementRequestEnded` for a
     *                                      request that no longer waits.
     */
    public function __invoke(DeclineReimbursementRequestRequest $request, ReimbursementRequestRecord $reimbursementRequestId): ReimbursementRequest|Refusal
    {
        $by = $this->actors->signedIn(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $declined = $this->requests->decline($reimbursementRequestId, $request->reason(), $by);

        return $declined instanceof Refusal ? $declined : $this->answers->one($declined);
    }
}
