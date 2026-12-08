<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Requests\InstructorPay\ApproveReimbursementRequestRequest;
use App\Http\Resources\InstructorPay\ReimbursementRequest;
use App\Models\InstructorPay\ReimbursementRequest as ReimbursementRequestRecord;
use App\Services\InstructorPay\ReimbursementRequestAnswers;
use App\Services\InstructorPay\ReimbursementRequests;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Approve a reimbursement request (docs/design.md INS-10): for the amount asked, or for less with a reason the
 * instructor reads, never below nothing and never above what was asked. The approval writes one line of the
 * instructor's pay for the class, of the type `reimbursement`, for the amount approved, approved as it is
 * written, in the same transaction, so the request's approval and the line cannot part. The line is owed and
 * paid as any approved line is, and is never corrected by the working out of what the instructor earned. The
 * instructor is told. The treasurer approves a request of their own as anyone's. An integration key given the
 * permission approves one, and the request and the line name the key (API-22). The answer is the request,
 * approved, naming its line.
 */
final readonly class ApproveReimbursementRequest
{
    /**
     * @param  ReimbursementRequests  $requests  Approves it.
     * @param  ReimbursementRequestAnswers  $answers  The answer.
     * @param  ActedByCaller  $actors  Who approves it: the person signed in, or an integration key.
     */
    public function __construct(
        private ReimbursementRequests $requests,
        private ReimbursementRequestAnswers $answers,
        private ActedByCaller $actors,
    ) {}

    /**
     * Approve it.
     *
     * @param  ApproveReimbursementRequestRequest  $request  The amount approved, where less, and why.
     * @param  ReimbursementRequestRecord  $reimbursementRequestId  The request the path names.
     * @return ReimbursementRequest|Refusal A refusal: `noCredential` for a caller who is neither a person on
     *                                      record nor an integration key; `reimbursementRequestEnded` for a
     *                                      request that no longer waits; `malformed` for an amount above what
     *                                      was asked, below nothing or in another currency, or a lesser amount
     *                                      with no reason.
     */
    public function __invoke(ApproveReimbursementRequestRequest $request, ReimbursementRequestRecord $reimbursementRequestId): ReimbursementRequest|Refusal
    {
        $by = $this->actors->signedIn(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $approved = $this->requests->approve($reimbursementRequestId, $request->amount(), $request->reason(), $by);

        return $approved instanceof Refusal ? $approved : $this->answers->one($approved);
    }
}
