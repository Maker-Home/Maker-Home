<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Resources\InstructorPay\PersonPayment as PersonPaymentResource;
use App\Models\InstructorPay\PersonPayment;
use App\Services\InstructorPay\PersonPaymentResources;

/**
 * Read one person payment (docs/design.md INS-6): how and when it was paid, the lines it covers in
 * full, its amount, who recorded it, and its void where it was voided. A role that sees money reads any; a
 * person reads their own. One the caller may not reach is refused exactly as one that does not exist is
 * refused them (SEC-10).
 */
final readonly class ReadPersonPayment
{
    /**
     * @param  PersonPaymentResources  $resources  The answer.
     */
    public function __construct(private PersonPaymentResources $resources) {}

    /**
     * Read it.
     *
     * @param  PersonPayment  $personPaymentId  The payment the path names.
     */
    public function __invoke(PersonPayment $personPaymentId): PersonPaymentResource
    {
        return $this->resources->one($personPaymentId);
    }
}
