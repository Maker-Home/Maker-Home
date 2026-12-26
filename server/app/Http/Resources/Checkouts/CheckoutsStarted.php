<?php

declare(strict_types=1);

namespace App\Http\Resources\Checkouts;

use App\Support\Checkouts\StartedCheckout;
use App\Support\Contract\Example;

/**
 * A checkout just begun (PAY-2): the checkout with how it is shown, and its secret,
 * given this once. The secret is the credential with which it is completed, read and tried again, and is
 * kept by the client that began it: the server keeps only its fingerprint.
 */
#[Example(['secret' => 'pK7xQ2mW9zR4tB8nD1vC6hJ3sF5gL0yE'])]
final readonly class CheckoutsStarted
{
    /**
     * @param  CheckoutsCheckout  $checkout  The checkout, with its presentation.
     * @param  string  $secret  Its secret, of at least 128 random bits, shown once.
     */
    public function __construct(
        public CheckoutsCheckout $checkout,
        public string $secret,
    ) {}

    /**
     * The answer for a checkout just begun.
     *
     * @param  StartedCheckout  $started  The checkout and its secret.
     */
    public static function of(StartedCheckout $started): self
    {
        return new self(CheckoutsCheckout::of($started->view), $started->secret);
    }
}
