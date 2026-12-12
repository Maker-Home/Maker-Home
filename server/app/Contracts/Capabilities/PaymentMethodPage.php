<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\PaymentFields;

/**
 * One page of the saved methods in a payment company's account (docs/design.md MIG-12).
 */
final readonly class PaymentMethodPage
{
    /**
     * @param  list<ListedPaymentMethod>  $methods  The methods, in the plugin's order.
     * @param  ?string  $nextCursor  Where the next page starts; null on the last page.
     *
     * @throws PluginNonsense When an item is not a listed method, or the cursor is not of a payment company's id's shape.
     */
    public function __construct(
        public array $methods,
        public ?string $nextCursor,
    ) {
        if (! PaymentFields::isListOf($methods, ListedPaymentMethod::class)) {
            throw new PluginNonsense('A page holds a list of values of its type, and nothing else.');
        }
        if ($nextCursor !== null && ! PaymentFields::isProviderReference($nextCursor)) {
            throw new PluginNonsense('A page\'s cursor has 1 to '.PaymentFields::REFERENCE_MAX_LENGTH.' printable characters.');
        }
    }
}
