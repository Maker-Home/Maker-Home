<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\LegacySubscriptions;

use App\Http\Requests\LegacySubscriptions\AssignHeldPaymentRequest;
use App\Http\Resources\LegacySubscriptions\HeldPayment as HeldPaymentResource;
use App\Models\LegacySubscriptions\HeldPayment;
use App\Services\LegacySubscriptions\HeldPayments;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Assign a held payment to the membership it was for (docs/design.md PAY-55, R308): the treasurer assigns
 * it from the held payment's page. It is recorded as a payment matched to that membership is recorded,
 * once, and its subscription is linked to the membership, so the next payment matches directly. It does
 * nothing more: giving it back instead is a refund, asked under the permission to refund. A second press
 * under the same key assigns it once.
 */
final readonly class AssignHeldPayment
{
    /**
     * @param  HeldPayments  $held  Assigns it.
     */
    public function __construct(private HeldPayments $held) {}

    /**
     * Assign it.
     *
     * @param  AssignHeldPaymentRequest  $request  The membership.
     * @param  HeldPayment  $heldPaymentId  The held payment the path named.
     * @return HeldPaymentResource|Refusal A refusal with code `unknownReference` for a membership that is not
     *                                     one there is; `membershipEnded` for one that has ended;
     *                                     `inChargeElsewhere` while the import source bills it;
     *                                     `currencyRefused` for a payment in another currency; `alreadyAssigned`
     *                                     for one assigned or given back already; `unavailable` while a report
     *                                     of its subscription is being taken, or its plugin is not installed.
     */
    public function __invoke(AssignHeldPaymentRequest $request, HeldPayment $heldPaymentId): HeldPaymentResource|Refusal
    {
        $assigned = $this->held->assign($heldPaymentId, $request->membershipId(), Caller::of($request));

        return $assigned instanceof Refusal ? $assigned : $this->held->getResource($assigned);
    }
}
