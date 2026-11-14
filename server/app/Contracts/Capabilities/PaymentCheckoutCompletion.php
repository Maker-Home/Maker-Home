<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * What the core asks a payment provider to complete a checkout with (docs/design.md section 8.2): the
 * checkout as it was begun, and what the payer's entry gave, passed on unread. For fields, that is the
 * object the provider's own script handed back; for a redirect, the query the payer came back with. The
 * core holds no card, so an entry that holds what could be a card's number is refused before any
 * provider is asked (PAY-1).
 */
final readonly class PaymentCheckoutCompletion
{
    /** The most entries the payer's entry holds, at any depth. */
    public const int MAX_ENTRIES = 50;

    /**
     * @param  string  $reference  The system's own id for the checkout's charge, as the checkout was begun with.
     * @param  string  $idempotencyKey  The key the call is made under, made from the row it serves.
     * @param  Money  $amount  What to charge, as the checkout was begun with.
     * @param  bool  $saveMethod  Whether to save the method, as the checkout was begun with.
     * @param  string  $description  What the charge is for.
     * @param  array<string, mixed>  $entry  What the payer's entry gave: text, numbers, yes or no and lists of them.
     *
     * @throws \InvalidArgumentException When a value is not of its shape, or the entry holds too much.
     */
    public function __construct(
        public string $reference,
        public string $idempotencyKey,
        public Money $amount,
        public bool $saveMethod,
        public string $description,
        public array $entry,
    ) {
        if (! PaymentFields::isReference($reference) || ! PaymentFields::isReference($idempotencyKey)) {
            throw new \InvalidArgumentException('A completion names its reference and its key in letters, digits and . _ : -.');
        }
        if (! PaymentFields::isAmount($amount) || ($amount->amount === 0 && ! $saveMethod) || ! PaymentFields::isWords($description)) {
            throw new \InvalidArgumentException('A completion charges an amount above nothing or saves a method, and says what it is for.');
        }
        if (count($entry, COUNT_RECURSIVE) > self::MAX_ENTRIES) {
            throw new \InvalidArgumentException('A payer\'s entry holds at most '.self::MAX_ENTRIES.' values.');
        }
    }
}
