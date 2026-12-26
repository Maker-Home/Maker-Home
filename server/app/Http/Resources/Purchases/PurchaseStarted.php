<?php

declare(strict_types=1);

namespace App\Http\Resources\Purchases;

use App\Support\Contract\Example;
use App\Support\Purchases\StartedPurchase;

/**
 * A purchase just made (PAY-2): the purchase and its secret, given this once. The secret is
 * the credential with which it is read, signed for, paid and completed, and is kept by the client that
 * made it: the server keeps only its fingerprint.
 */
#[Example(['secret' => 'pK7xQ2mW9zR4tB8nD1vC6hJ3sF5gL0yE'])]
final readonly class PurchaseStarted
{
    /**
     * @param  Purchase  $purchase  The purchase.
     * @param  string  $secret  Its secret, of at least 128 random bits, shown once.
     */
    public function __construct(
        public Purchase $purchase,
        public string $secret,
    ) {}

    /**
     * The answer for a purchase just made.
     *
     * @param  StartedPurchase  $started  The purchase and its secret.
     */
    public static function of(StartedPurchase $started): self
    {
        return new self(Purchase::of($started->view), $started->secret);
    }
}
