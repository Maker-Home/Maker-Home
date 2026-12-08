<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Resources\InstructorPay\ReimbursementRequest;
use App\Models\InstructorPay\ReimbursementRequest as ReimbursementRequestRecord;
use App\Services\InstructorPay\ReimbursementRequestAnswers;

/**
 * Read one reimbursement request (docs/design.md INS-12), as the lists answer it: to a role that reads
 * instructor pay, and to the instructor who asked. Anyone else is refused exactly as an id that names nothing
 * is refused them (SEC-10).
 */
final readonly class ReadReimbursementRequest
{
    /**
     * @param  ReimbursementRequestAnswers  $answers  The answer.
     */
    public function __construct(private ReimbursementRequestAnswers $answers) {}

    /**
     * The request.
     *
     * @param  ReimbursementRequestRecord  $reimbursementRequestId  The request the path names.
     */
    public function __invoke(ReimbursementRequestRecord $reimbursementRequestId): ReimbursementRequest
    {
        return $this->answers->one($reimbursementRequestId);
    }
}
