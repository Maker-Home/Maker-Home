<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * One page of the saved methods in a provider's account (docs/design.md MIG-12).
 */
final readonly class PaymentMethodPage
{
    /**
     * @param  list<PaymentAdoptableMethod>  $methods  The methods, in the provider's order.
     * @param  ?string  $nextCursor  Where the next page starts; null on the last page.
     */
    public function __construct(
        public array $methods,
        public ?string $nextCursor,
    ) {}
}
