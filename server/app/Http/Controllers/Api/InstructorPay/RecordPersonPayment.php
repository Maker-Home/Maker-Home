<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Middleware\ResolveInputIds;
use App\Http\Requests\InstructorPay\RecordPersonPaymentRequest;
use App\Http\Resources\InstructorPay\PersonPayment as PersonPaymentResource;
use App\Models\People\Person;
use App\Services\InstructorPay\PersonPaymentResources;
use App\Services\InstructorPay\PersonPayments;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Support\Api\Caller;
use App\Support\Api\InputRecords;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Record a person payment made outside the system (docs/design.md INS-6, P7): the treasurer paid
 * by cash, check or transfer, and records how, its reference, the day and a note against the approved lines
 * of the instructor it covers. Those lines are then paid, and the payment's amount is their total, above
 * nothing: a line below nothing, a correction after the instructor was paid, is netted against the others.
 * A line is on one payment that stands at most, so two payments of the same lines at once record one.
 *
 * An integration key given the permission records a payment as the treasurer does, and the payment names
 * the key as who recorded it (API-22), so an accounting package can read back what it paid. A repeat with
 * the same idempotency key answers the first payment and records none.
 */
final readonly class RecordPersonPayment
{
    /**
     * @param  PersonPayments  $payments  Records it.
     * @param  PersonPaymentResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who records it: the caller's person, or an integration key.
     */
    public function __construct(
        private PersonPayments $payments,
        private PersonPaymentResources $resources,
        private ActedByCaller $actors,
    ) {}

    /**
     * Record it.
     *
     * @param  RecordPersonPaymentRequest  $request  The person, the lines and how it was paid.
     * @return PersonPaymentResource|Refusal The payment, or a refusal: `unknownReference` for a person not on file and
     *                                       naming each line not found; `earningNotPayable` naming each line that waits, is
     *                                       another person's or is paid already; `invalidArgument` for lines in two
     *                                       currencies; `nothingOwed` for lines that total nothing or less; `unavailable`
     *                                       while the update that adds the payments has not run.
     */
    public function __invoke(RecordPersonPaymentRequest $request): PersonPaymentResource|Refusal
    {
        $by = $this->actors->signedIn(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $instructor = InputRecords::of($request)->one('personId', Person::class);
        if ($instructor === null) {
            return ResolveInputIds::unknown('personId');
        }
        $payment = $this->payments->record($instructor, $request->earningIds(), $request->howPaid(), $request->reference(), $request->paidOn(), $request->note(), $by);

        return $payment instanceof Refusal ? $payment : $this->resources->one($payment);
    }
}
