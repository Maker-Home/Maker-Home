<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reimbursements;

use App\Http\Requests\Reimbursements\VoidReimbursementRequestRequest;
use App\Http\Resources\Reimbursements\ReimbursementRequest;
use App\Models\Reimbursements\ReimbursementRequest as ReimbursementRequestRecord;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Reimbursements\ReimbursementRequestResources;
use App\Services\Reimbursements\ReimbursementRequests;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Void an approval of a reimbursement request made by mistake (docs/design.md PAY-77), with a reason the person
 * who asked is told. A request paid out is voided while its line is not paid: the void writes a second
 * `reimbursement` line for the negated amount, naming the request's line, approved as it is written, so the two
 * net to nothing; a request whose line is on a payment that stands is not voided, the payment is voided first.
 * A request given as credit is voided while none of the credit is spent or paid out: the void writes a row on
 * the ledger that takes the credit back whole. Nothing is edited or removed (P7), and the request reads voided.
 * A voided request is not asked again under its id. An integration key given the permission voids one, and the
 * line or the ledger's row names the key (API-22). A repeat with the same key answers the first void.
 */
final readonly class VoidReimbursementRequest
{
    /**
     * @param  ReimbursementRequests  $requests  Voids it.
     * @param  ReimbursementRequestResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who voids it: the person signed in, or an integration key.
     */
    public function __construct(
        private ReimbursementRequests $requests,
        private ReimbursementRequestResources $resources,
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
     *                                      its line is on a payment that stands; `notEnoughCredit` where any of
     *                                      its credit is spent, paid out or held; `notFound` for a person merged
     *                                      into another while it was on its way.
     */
    public function __invoke(VoidReimbursementRequestRequest $request, ReimbursementRequestRecord $reimbursementRequestId): ReimbursementRequest|Refusal
    {
        $by = $this->actors->signedIn(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $voided = $this->requests->void($reimbursementRequestId, $request->reason(), $by);

        return $voided instanceof Refusal ? $voided : $this->resources->one($voided);
    }
}
