<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * One page of a payment company's payouts over a period (docs/design.md PAY-51).
 */
final readonly class PaymentSettlementPage
{
    /**
     * @param  list<PaymentSettlement>  $settlements  The payouts, in the provider's order.
     * @param  ?string  $nextCursor  Where the next page starts; null on the last page.
     */
    public function __construct(
        public array $settlements,
        public ?string $nextCursor,
    ) {}
}
