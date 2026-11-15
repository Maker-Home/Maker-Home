<?php

declare(strict_types=1);

namespace App\Contracts\Payments;

/**
 * Who starts a checkout, as the checkout guard counts it (docs/design.md SEC-12). A public attempt is
 * counted by the caller's address, by the email typed, by the link a payment came through and for its
 * event, and once among every public form together. A signed-in payer paying their own invoice is counted
 * as that payer alone: never challenged or paused, and refused only once their own declines or starts
 * reach the number for one source. The method's fingerprint is not known when a checkout starts, so it
 * comes with the outcome ({@see CheckoutGuard::noteOutcome()}).
 */
final readonly class CheckoutAttempt
{
    /**
     * @param  string  $address  The caller's address, as the rate limits count it.
     * @param  ?string  $email  The email address the payer typed, as typed; null where none was asked, as
     *                          for a signed-in payer.
     * @param  ?string  $linkId  The public id of the single-purpose link the payment comes through, as a
     *                           payment link's (PAY-24); null for none.
     * @param  ?string  $eventId  The public id of the event whose checkout it is; null for a checkout of no
     *                            event.
     * @param  ?string  $payerPersonId  The public id of the signed-in person paying their own invoice; null
     *                                  for a payer who is not signed in.
     *
     * @throws \InvalidArgumentException When the address is empty.
     */
    public function __construct(
        public string $address,
        public ?string $email = null,
        public ?string $linkId = null,
        public ?string $eventId = null,
        public ?string $payerPersonId = null,
    ) {
        if (trim($address) === '') {
            throw new \InvalidArgumentException('A checkout attempt is counted by the address it came from.');
        }
    }
}
