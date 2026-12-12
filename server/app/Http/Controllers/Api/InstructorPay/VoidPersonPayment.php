<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Requests\InstructorPay\VoidPersonPaymentRequest;
use App\Http\Resources\InstructorPay\PersonPayment as PersonPaymentResource;
use App\Models\InstructorPay\PersonPayment;
use App\Services\InstructorPay\PersonPaymentResources;
use App\Services\InstructorPay\PersonPayments;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Void a person payment recorded by mistake (docs/design.md INS-6, P7), with a reason. The
 * payment is kept as it was written, and the void is a record of its own that says who made it and why.
 * The lines it covered are owed again, so a payment can be recorded for them anew. A payment is voided
 * once. An integration key given the permission voids one as the treasurer does, and the void names the key
 * (API-22). A repeat with the same idempotency key answers the first void.
 */
final readonly class VoidPersonPayment
{
    /**
     * @param  PersonPayments  $payments  Voids it.
     * @param  PersonPaymentResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who voids it: the caller's person, or an integration key.
     */
    public function __construct(
        private PersonPayments $payments,
        private PersonPaymentResources $resources,
        private ActedByCaller $actors,
    ) {}

    /**
     * Void it.
     *
     * @param  VoidPersonPaymentRequest  $request  Why.
     * @param  PersonPayment  $personPaymentId  The payment the path names.
     * @return PersonPaymentResource|Refusal The payment with its void, or a refusal: `paymentVoided` for one voided already.
     */
    public function __invoke(VoidPersonPaymentRequest $request, PersonPayment $personPaymentId): PersonPaymentResource|Refusal
    {
        $by = $this->actors->signedIn(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $void = $this->payments->void($personPaymentId, $request->reason(), $by);

        return $void instanceof Refusal ? $void : $this->resources->one($personPaymentId);
    }
}
