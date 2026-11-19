<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Resources\InstructorPay\InstructorPaymentDueList;
use App\Services\InstructorPay\InstructorPaymentAnswers;

/**
 * What each instructor is owed and not paid yet (docs/design.md INS-5, INS-6): for each instructor with an
 * approved line on no payment that stands whose amount is not nothing, one item for each currency, with
 * those lines in full and their total, and whether a payment can be recorded for it, which it can only
 * where the total is above nothing. By the instructor's name, one page, read in a fixed number of
 * statements. Given to a role that sees money.
 */
final readonly class ListInstructorPaymentsDue
{
    /**
     * @param  InstructorPaymentAnswers  $answers  What is owed.
     */
    public function __construct(private InstructorPaymentAnswers $answers) {}

    /**
     * Every item.
     */
    public function __invoke(): InstructorPaymentDueList
    {
        return new InstructorPaymentDueList($this->answers->due());
    }
}
