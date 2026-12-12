<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\PaymentFields;

/**
 * One page of the charges and refunds a payment company made over a period (docs/design.md PAY-14).
 */
final readonly class PaymentTransactionPage
{
    /**
     * @param  list<PaymentTransaction>  $transactions  The transactions, in the plugin's order.
     * @param  ?string  $nextCursor  Where the next page starts; null on the last page.
     *
     * @throws PluginNonsense When an item is not a transaction, or the cursor is not of a payment company's id's shape.
     */
    public function __construct(
        public array $transactions,
        public ?string $nextCursor,
    ) {
        if (! PaymentFields::isListOf($transactions, PaymentTransaction::class)) {
            throw new PluginNonsense('A page holds a list of values of its type, and nothing else.');
        }
        if ($nextCursor !== null && ! PaymentFields::isProviderReference($nextCursor)) {
            throw new PluginNonsense('A page\'s cursor has 1 to '.PaymentFields::REFERENCE_MAX_LENGTH.' printable characters.');
        }
    }
}
