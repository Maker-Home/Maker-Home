<?php

declare(strict_types=1);

namespace App\Support\CheckoutGuard;

use App\Enums\CheckoutGuard\CheckoutGuardSource;

/**
 * One source a checkout's outcome is counted by, as the counts keep it (docs/design.md SEC-12): its kind
 * and the key it is counted under, which is the value itself for an address, a link or an event, and a
 * fingerprint under a key of the server's own for an email address or a payment method.
 */
final readonly class CountedSource
{
    /**
     * @param  CheckoutGuardSource  $kind  What it is.
     * @param  string  $key  What it is counted under.
     *
     * @throws \InvalidArgumentException When the key is empty.
     */
    public function __construct(
        public CheckoutGuardSource $kind,
        public string $key,
    ) {
        if ($key === '') {
            throw new \InvalidArgumentException('A source is counted under a key.');
        }
    }
}
