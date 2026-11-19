<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Requests\InstructorPay\VoidInstructorPaymentRequest;
use App\Http\Resources\InstructorPay\InstructorPayment as Answer;
use App\Models\InstructorPay\InstructorPayment;
use App\Services\InstructorPay\InstructorPaymentAnswers;
use App\Services\InstructorPay\InstructorPayments;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Void a payment to an instructor recorded by mistake (docs/design.md INS-6, P7), with a reason. The
 * payment is kept as it was written, and the void is a record of its own that says who made it and why.
 * The lines it covered are owed again, so a payment can be recorded for them anew. A payment is voided
 * once. An integration key given the permission voids one as the treasurer does, and the void names the key
 * (API-22). A repeat with the same idempotency key answers the first void.
 */
final readonly class VoidInstructorPayment
{
    /**
     * @param  InstructorPayments  $payments  Voids it.
     * @param  InstructorPaymentAnswers  $answers  The answer.
     * @param  ActedByCaller  $actors  Who voids it: the caller's person, or an integration key.
     */
    public function __construct(
        private InstructorPayments $payments,
        private InstructorPaymentAnswers $answers,
        private ActedByCaller $actors,
    ) {}

    /**
     * Void it.
     *
     * @param  VoidInstructorPaymentRequest  $request  Why.
     * @param  InstructorPayment  $instructorPaymentId  The payment the path names.
     * @return Answer|Refusal The payment with its void, or a refusal: `paymentVoided` for one voided already.
     */
    public function __invoke(VoidInstructorPaymentRequest $request, InstructorPayment $instructorPaymentId): Answer|Refusal
    {
        $by = $this->actors->signedIn(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $void = $this->payments->void($instructorPaymentId, $request->reason(), $by);

        return $void instanceof Refusal ? $void : $this->answers->one($instructorPaymentId);
    }
}
