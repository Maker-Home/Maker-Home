<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * What the core asks a payment plugin to begin a checkout for (docs/design.md section 8.2): an amount
 * to charge, a method to save, or both, under the system's own id for the checkout, which the payment company
 * keeps as its reference for the charge the checkout makes. It may also carry the two addresses a payer
 * sent away comes back to, exactly as a registered frontend holds them, and the `state` value that names
 * the checkout on the way back; the core finds the checkout by that value and never by anything in the
 * address (R247). A plugin that sends the payer to its company's own page is always given them. A plugin
 * that shows its fields on the checkout page is given them where the client gave them, since its
 * company's script may send the whole page away and bring the payer back.
 */
final readonly class PaymentCheckoutRequest
{
    /** The fewest characters a state has: enough that one cannot be guessed. */
    public const int STATE_MIN_LENGTH = 16;

    /** The most characters a state has. */
    public const int STATE_MAX_LENGTH = 200;

    /**
     * @param  string  $reference  The system's own id for the checkout's charge, which the payment company keeps as its reference.
     * @param  string  $idempotencyKey  The key the call is made under, made from the row it serves.
     * @param  Money  $amount  What to charge; nothing (0) only when the checkout saves a method and charges nothing.
     * @param  bool  $saveMethod  Whether the method the payer enters is saved, to be charged later.
     * @param  string  $description  What the charge is for, as the payer's statement may show it.
     * @param  ?string  $returnAddress  Where a payer sent away comes back after going through with it.
     * @param  ?string  $cancelAddress  Where a payer sent away comes back after turning back.
     * @param  ?string  $state  The value that names the checkout on the way back.
     *
     * @throws \InvalidArgumentException When a value is not of its shape, nothing is asked, or the
     *                                   addresses and the state are not given together.
     */
    public function __construct(
        public string $reference,
        public string $idempotencyKey,
        public Money $amount,
        public bool $saveMethod,
        public string $description,
        public ?string $returnAddress = null,
        public ?string $cancelAddress = null,
        public ?string $state = null,
    ) {
        if (! PaymentFields::isReference($reference) || ! PaymentFields::isReference($idempotencyKey)) {
            throw new \InvalidArgumentException('A checkout names its reference and its key in letters, digits and . _ : -.');
        }
        if (! PaymentFields::isAmount($amount) || ($amount->amount === 0 && ! $saveMethod)) {
            throw new \InvalidArgumentException('A checkout charges an amount above nothing, or saves a method.');
        }
        if (! PaymentFields::isWords($description)) {
            throw new \InvalidArgumentException('A checkout says what it is for in at most '.PaymentFields::WORDS_MAX_LENGTH.' characters.');
        }
        $given = array_filter([$returnAddress, $cancelAddress, $state], static fn (?string $value): bool => $value !== null);
        if ($given !== [] && count($given) !== 3) {
            throw new \InvalidArgumentException('The return address, the cancel address and the state are given together.');
        }
        if ($returnAddress !== null && (! PaymentFields::isAddress($returnAddress) || ! PaymentFields::isAddress((string) $cancelAddress)
            || preg_match('/^[A-Za-z0-9_-]{'.self::STATE_MIN_LENGTH.','.self::STATE_MAX_LENGTH.'}\z/', (string) $state) !== 1)) {
            throw new \InvalidArgumentException('The addresses are absolute, HTTPS or HTTP on a localhost name, and the state is '.self::STATE_MIN_LENGTH.' to '.self::STATE_MAX_LENGTH.' letters, digits, dashes and underscores.');
        }
    }

    /**
     * Whether it gives the addresses a payer sent away comes back to, whatever way the plugin presents.
     */
    public function givesReturn(): bool
    {
        return $this->returnAddress !== null;
    }
}
