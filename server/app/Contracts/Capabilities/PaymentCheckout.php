<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\PaymentFields;

/**
 * What a payment plugin answers when it creates a checkout (docs/design.md section 8.2): how the
 * checkout is shown, and the payment company's own id for it where it gives one. Nothing has been charged.
 */
final readonly class PaymentCheckout
{
    /**
     * @param  PaymentPresentation  $presentation  How the checkout is shown.
     * @param  ?string  $providerReference  The payment company's own id for the checkout; null where it gives none.
     * @param  ?\DateTimeImmutable  $expiresAt  When the payment company lets it run out; null where it does not say.
     *
     * @throws PluginNonsense When the payment company's id is not of its shape.
     */
    public function __construct(
        public PaymentPresentation $presentation,
        public ?string $providerReference = null,
        public ?\DateTimeImmutable $expiresAt = null,
    ) {
        if ($providerReference !== null && ! PaymentFields::isProviderReference($providerReference)) {
            throw new PluginNonsense('A checkout\'s id at the payment company has 1 to '.PaymentFields::REFERENCE_MAX_LENGTH.' printable characters and no card number.');
        }
    }
}
