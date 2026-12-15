<?php

declare(strict_types=1);

namespace App\Contracts\Payments;

use App\Support\Api\Caller;

/**
 * Who starts a checkout, as the checkout guard counts it (docs/design.md SEC-12). A public attempt is
 * counted by the caller's address, by the email typed, by the link a payment came through and for its
 * session, and once among every public form together. A signed-in payer paying their own invoice is counted
 * as that payer alone: never challenged or paused, and refused only once their own declines or starts
 * reach the number for one source. A caller who is somebody, a person signed in, a personal token or an
 * integration key calling for itself, is never asked a challenge, and is counted as any attempt is
 * ({@see Caller::isSomebody()}). The method's fingerprint is not known when a checkout starts, so it
 * comes with the outcome ({@see CheckoutGuard::recordResult()}).
 */
final readonly class CheckoutAttempt
{
    /**
     * @param  string  $address  The caller's address, as the rate limits count it.
     * @param  ?string  $email  The email address the payer typed, as typed; null where none was asked, as
     *                          for a signed-in payer.
     * @param  ?string  $linkId  The public id of the single-purpose link the payment comes through, as a
     *                           payment link's (PAY-24); null for none.
     * @param  ?string  $sessionId  The public id of the session whose checkout it is; null for a checkout of no
     *                              session.
     * @param  ?string  $payerPersonId  The public id of the signed-in person paying their own invoice; null
     *                                  for a payer who is not signed in.
     * @param  bool  $callerIsSomebody  Whether the caller is somebody, never asked a challenge; false for a
     *                                  caller who is nobody, a visitor or a link's token.
     *
     * @throws \InvalidArgumentException When the address is empty.
     */
    public function __construct(
        public string $address,
        public ?string $email = null,
        public ?string $linkId = null,
        public ?string $sessionId = null,
        public ?string $payerPersonId = null,
        public bool $callerIsSomebody = false,
    ) {
        if (trim($address) === '') {
            throw new \InvalidArgumentException('A checkout attempt is counted by the address it came from.');
        }
    }

    /**
     * The same attempt, made by a caller who is somebody or not: a checkout begun again is counted as it
     * was begun, and asked a challenge as its caller now is.
     *
     * @param  bool  $callerIsSomebody  Whether the caller now is somebody.
     */
    public function withCaller(bool $callerIsSomebody): self
    {
        return new self($this->address, $this->email, $this->linkId, $this->sessionId, $this->payerPersonId, $callerIsSomebody);
    }
}
