<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\PaymentFields;

/**
 * What a payment provider answers when it begins a checkout (docs/design.md section 8.2): how the
 * checkout is shown, and the provider's own id for it where it gives one. Nothing has been charged.
 */
final readonly class PaymentCheckoutStart
{
    /**
     * @param  PaymentPresentation  $presentation  How the checkout is shown.
     * @param  ?string  $providerReference  The provider's own id for the checkout; null where it gives none.
     * @param  ?\DateTimeImmutable  $expiresAt  When the provider lets it run out; null where it does not say.
     *
     * @throws ProviderNonsense When the provider's id is not of its shape.
     */
    public function __construct(
        public PaymentPresentation $presentation,
        public ?string $providerReference = null,
        public ?\DateTimeImmutable $expiresAt = null,
    ) {
        if ($providerReference !== null && ! PaymentFields::isProviderReference($providerReference)) {
            throw new ProviderNonsense('A checkout\'s id at the provider has 1 to '.PaymentFields::REFERENCE_MAX_LENGTH.' printable characters and no card number.');
        }
    }
}
