<?php

declare(strict_types=1);

namespace App\Support\Checkouts;

/**
 * A checkout just begun (decision 24 of the plan): as read, with how it is shown, and its secret, shown
 * this once. Only the secret's fingerprint is kept.
 */
final readonly class StartedCheckout
{
    /**
     * @param  CheckoutView  $view  The checkout, with its presentation.
     * @param  string  $secret  Its secret, the credential its completion, reads and retries are made with.
     */
    public function __construct(
        public CheckoutView $view,
        #[\SensitiveParameter] public string $secret,
    ) {}

    /**
     * The started checkout with its secret hidden, for a dump.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['checkoutId' => $this->view->checkout->public_id, 'secret' => '(hidden)'];
    }
}
