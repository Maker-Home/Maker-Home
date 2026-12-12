<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * What the core asks a payment plugin to charge to a saved method, with the payer away (docs/design.md
 * section 8.2, PAY-16): an amount, under the system's own id for the charge, which the payment company keeps as
 * its reference, and an idempotency key made from the row the charge serves, and whether the charge is one
 * of a series on a fixed interval, which a payment company may ask to be told. A repeat of the same
 * request charges once. No dump, log or JSON of it shows the method's token.
 */
final readonly class PaymentChargeRequest implements \JsonSerializable
{
    /**
     * @param  string  $referenceId  The system's own id for the charge.
     * @param  string  $idempotencyKey  The key the call is made under, made from the row it serves.
     * @param  string  $methodToken  The saved method's token, as the payment company gave it.
     * @param  Money  $amount  What to charge, above nothing.
     * @param  string  $description  What the charge is for, as the payer's statement may show it.
     * @param  bool  $recurring  Whether the charge is one of a series on a fixed interval, such as a renewal.
     *
     * @throws \InvalidArgumentException When a value is not of its shape.
     */
    public function __construct(
        public string $referenceId,
        public string $idempotencyKey,
        #[\SensitiveParameter] public string $methodToken,
        public Money $amount,
        public string $description,
        public bool $recurring = false,
    ) {
        if (! PaymentFields::isReference($referenceId) || ! PaymentFields::isReference($idempotencyKey)) {
            throw new \InvalidArgumentException('A charge names its reference and its key in letters, digits and . _ : -.');
        }
        if ($methodToken === '' || ! PaymentFields::isAmount($amount) || $amount->amount === 0 || ! PaymentFields::isWords($description)) {
            throw new \InvalidArgumentException('A charge names its method, an amount above nothing and what it is for.');
        }
    }

    /**
     * The request with its token hidden, for a dump or a log.
     *
     * @return array<string, string|int|bool>
     */
    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    /**
     * The request with its token hidden, as JSON and as the logger writes it.
     *
     * @return array<string, string|int|bool>
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return ['referenceId' => $this->referenceId, 'idempotencyKey' => $this->idempotencyKey, 'methodToken' => '(hidden)', 'amount' => $this->amount->amount, 'currency' => $this->amount->currency, 'description' => $this->description, 'recurring' => $this->recurring];
    }
}
