<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reimbursements;

use App\Http\Requests\Reimbursements\ApproveReimbursementRequestRequest;
use App\Http\Resources\Reimbursements\ReimbursementRequest;
use App\Models\Reimbursements\ReimbursementRequest as ReimbursementRequestRecord;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Reimbursements\ReimbursementRequestResources;
use App\Services\Reimbursements\ReimbursementRequests;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Approve a reimbursement request (docs/design.md PAY-75, PAY-76): for the amount asked, or for any other amount
 * not below nothing with a reason the person who asked reads, the way it is paid back stated, the person's way
 * where none is sent. Paid out, the approval writes one line owed to the person, of the type `reimbursement`,
 * naming the session where the request does, approved as it is written, owed and paid as any approved line is and
 * never corrected by the working out of what an instructor earned. As credit, it writes one credit to the person
 * on the ledger, which names the request, and comes off their next purchase or dues by itself. Either is written
 * in the same transaction as the approval, so the two cannot part. The person is told. The treasurer approves a
 * request of their own as anyone's. An integration key given the permission approves one, and the request names
 * the key (API-22). The answer is the request, approved, naming its line or its credit.
 */
final readonly class ApproveReimbursementRequest
{
    /**
     * @param  ReimbursementRequests  $requests  Approves it.
     * @param  ReimbursementRequestResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who approves it: the person signed in, or an integration key.
     */
    public function __construct(
        private ReimbursementRequests $requests,
        private ReimbursementRequestResources $resources,
        private ActedByCaller $actors,
    ) {}

    /**
     * Approve it.
     *
     * @param  ApproveReimbursementRequestRequest  $request  The amount approved, where it differs, why, and the way.
     * @param  ReimbursementRequestRecord  $reimbursementRequestId  The request the path names.
     * @return ReimbursementRequest|Refusal A refusal: `noCredential` for a caller who is neither a person on
     *                                      record nor an integration key; `reimbursementRequestEnded` for a
     *                                      request that no longer waits; `invalidArgument` for an amount below
     *                                      nothing or in another currency, or one that differs from what was
     *                                      asked with no reason, or of nothing as credit; `notFound` for a person
     *                                      merged into another while the credit was on its way.
     */
    public function __invoke(ApproveReimbursementRequestRequest $request, ReimbursementRequestRecord $reimbursementRequestId): ReimbursementRequest|Refusal
    {
        $by = $this->actors->signedIn(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $approved = $this->requests->approve($reimbursementRequestId, $request->amount(), $request->reason(), $request->way(), $by, $request->expenseAccount());

        return $approved instanceof Refusal ? $approved : $this->resources->one($approved);
    }
}
