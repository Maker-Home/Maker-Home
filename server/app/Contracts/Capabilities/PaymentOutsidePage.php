<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * One page of the payments taken at a payment provider outside this system (docs/design.md PAY-61).
 */
final readonly class PaymentOutsidePage
{
    /**
     * @param  list<PaymentOutsidePayment>  $payments  The payments, in the provider's order.
     * @param  ?string  $nextCursor  Where the next page starts; null on the last page.
     */
    public function __construct(
        public array $payments,
        public ?string $nextCursor,
    ) {}
}
