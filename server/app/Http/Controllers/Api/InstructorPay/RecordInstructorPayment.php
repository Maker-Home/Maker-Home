<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\InstructorPay\RecordInstructorPaymentRequest;
use App\Http\Resources\InstructorPay\InstructorPayment as Answer;
use App\Services\InstructorPay\InstructorPaymentAnswers;
use App\Services\InstructorPay\InstructorPayments;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Record a payment made to an instructor outside the system (docs/design.md INS-6, P7): the treasurer paid
 * by cash, check or transfer, and records how, its reference, the day and a note against the approved lines
 * of the instructor it covers. Those lines are then paid, and the payment's amount is their total, above
 * nothing: a line below nothing, a correction after the instructor was paid, is netted against the others.
 * A line is on one payment that stands at most, so two payments of the same lines at once record one.
 *
 * An integration key given the permission records a payment as the treasurer does, and the payment names
 * the key as who recorded it (API-22), so an accounting package can read back what it paid. A repeat with
 * the same idempotency key answers the first payment and records none.
 */
final readonly class RecordInstructorPayment
{
    /**
     * @param  InstructorPayments  $payments  Records it.
     * @param  InstructorPaymentAnswers  $answers  The answer.
     * @param  PersonRecords  $people  The instructor.
     * @param  ActedByCaller  $actors  Who records it: the caller's person, or an integration key.
     */
    public function __construct(
        private InstructorPayments $payments,
        private InstructorPaymentAnswers $answers,
        private PersonRecords $people,
        private ActedByCaller $actors,
    ) {}

    /**
     * Record it.
     *
     * @param  RecordInstructorPaymentRequest  $request  The instructor, the lines and how it was paid.
     * @return Answer|Refusal The payment, or a refusal: `unknownReference` for an instructor not on file and
     *                        naming each line not found; `earningNotPayable` naming each line that waits, is
     *                        another instructor's or is paid already; `malformed` for lines in two
     *                        currencies; `nothingOwed` for lines that total nothing or less; `unavailable`
     *                        while the update that adds the payments has not run.
     */
    public function __invoke(RecordInstructorPaymentRequest $request): Answer|Refusal
    {
        $by = $this->actors->signedIn(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $instructor = $this->people->find($request->personId());
        if ($instructor === null) {
            return new Refusal(RefusalCode::UnknownReference, 'That instructor was not found.', 'personId names no person.', ['personId' => 'No such person.']);
        }
        $payment = $this->payments->record($instructor, $request->earningIds(), $request->howPaid(), $request->reference(), $request->paidOn(), $request->note(), $by);

        return $payment instanceof Refusal ? $payment : $this->answers->one($payment);
    }
}
