<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

/**
 * A page of payments to instructors (docs/design.md INS-6), the newest day paid first.
 */
final readonly class InstructorPaymentList
{
    /**
     * @param  list<InstructorPayment>  $items  The payments.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
