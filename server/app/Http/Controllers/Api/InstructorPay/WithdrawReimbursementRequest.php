<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Contracts\People\PersonRecords;
use App\Http\Resources\InstructorPay\ReimbursementRequest;
use App\Models\InstructorPay\ReimbursementRequest as ReimbursementRequestRecord;
use App\Services\InstructorPay\ReimbursementRequestAnswers;
use App\Services\InstructorPay\ReimbursementRequests;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Withdraw a reimbursement request (docs/design.md INS-9): the instructor who asked takes it back while it
 * waits, and it leaves the treasurer's list. Twice is the same as once. Another person's request is refused
 * exactly as one that is not there is refused them (SEC-10), by the permission, which the relationship own
 * alone gives. The answer is the request, withdrawn, with its
 * new tag.
 */
final readonly class WithdrawReimbursementRequest
{
    /**
     * @param  ReimbursementRequests  $requests  Withdraws it.
     * @param  PersonRecords  $people  Who withdraws it.
     * @param  ReimbursementRequestAnswers  $answers  The answer.
     */
    public function __construct(
        private ReimbursementRequests $requests,
        private PersonRecords $people,
        private ReimbursementRequestAnswers $answers,
    ) {}

    /**
     * Withdraw it.
     *
     * @param  Request  $request  The call, which carries nothing.
     * @param  ReimbursementRequestRecord  $reimbursementRequestId  The request the path names.
     * @return ReimbursementRequest|Refusal The request, withdrawn; a refusal with code `noCredential` for a
     *                                      caller who is not a person signed in; `reimbursementRequestEnded`
     *                                      for one approved or declined. Another person's request is refused by
     *                                      its permission, which only the instructor who asked holds.
     */
    public function __invoke(Request $request, ReimbursementRequestRecord $reimbursementRequestId): ReimbursementRequest|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = $signedIn === null ? null : $this->people->find($signedIn->value);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $withdrawn = $this->requests->withdraw($reimbursementRequestId, $by);

        return $withdrawn instanceof Refusal ? $withdrawn : $this->answers->one($withdrawn);
    }
}
