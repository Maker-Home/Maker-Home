<?php

declare(strict_types=1);

namespace App\Support\Purchases;

/**
 * The earlier purchase a new one replaces, as a caller not signed in sends it (docs/design.md PAY-2,
 * SEC-13): its id and the secret it was made with, which alone lets the caller cancel it, so a stranger
 * who types an address stops no purchase of its owner.
 */
final readonly class PurchaseReplacement
{
    /**
     * @param  string  $purchaseId  The earlier purchase's public id.
     * @param  string  $secret  The secret it was made with.
     */
    public function __construct(
        public string $purchaseId,
        #[\SensitiveParameter] public string $secret,
    ) {}
}
