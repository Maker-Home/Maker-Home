<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Resources\InstructorPay\InstructorPayment as Answer;
use App\Models\InstructorPay\InstructorPayment;
use App\Services\InstructorPay\InstructorPaymentAnswers;

/**
 * Read one payment to an instructor (docs/design.md INS-6): how and when it was paid, the lines it covers in
 * full, its amount, who recorded it, and its void where it was voided. A role that sees money reads any; a
 * person reads their own. One the caller may not reach is refused exactly as one that does not exist is
 * refused them (SEC-10).
 */
final readonly class ReadInstructorPayment
{
    /**
     * @param  InstructorPaymentAnswers  $answers  The answer.
     */
    public function __construct(private InstructorPaymentAnswers $answers) {}

    /**
     * Read it.
     *
     * @param  InstructorPayment  $instructorPaymentId  The payment the path names.
     */
    public function __invoke(InstructorPayment $instructorPaymentId): Answer
    {
        return $this->answers->one($instructorPaymentId);
    }
}
