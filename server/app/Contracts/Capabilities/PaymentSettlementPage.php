<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\PaymentFields;

/**
 * One page of a payment company's payouts over a period (docs/design.md PAY-51).
 */
final readonly class PaymentSettlementPage
{
    /**
     * @param  list<PaymentSettlement>  $settlements  The payouts, in the provider's order.
     * @param  ?string  $nextCursor  Where the next page starts; null on the last page.
     *
     * @throws ProviderNonsense When an item is not a payout, or the cursor is not of a provider's id's shape.
     */
    public function __construct(
        public array $settlements,
        public ?string $nextCursor,
    ) {
        if (! PaymentFields::isListOf($settlements, PaymentSettlement::class)) {
            throw new ProviderNonsense('A page holds a list of values of its kind, and nothing else.');
        }
        if ($nextCursor !== null && ! PaymentFields::isProviderReference($nextCursor)) {
            throw new ProviderNonsense('A page\'s cursor has 1 to '.PaymentFields::REFERENCE_MAX_LENGTH.' printable characters.');
        }
    }
}
