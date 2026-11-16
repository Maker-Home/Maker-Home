<?php

declare(strict_types=1);

namespace App\Support\Purchases;

/**
 * A purchase just opened, with its secret, which is given this once.
 */
final readonly class StartedPurchase
{
    /**
     * @param  PurchaseView  $view  The purchase.
     * @param  string  $secret  Its secret, of at least 128 random bits.
     */
    public function __construct(
        public PurchaseView $view,
        #[\SensitiveParameter]
        public string $secret,
    ) {}
}
