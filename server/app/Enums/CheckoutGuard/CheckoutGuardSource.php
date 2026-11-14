<?php

declare(strict_types=1);

namespace App\Enums\CheckoutGuard;

/**
 * What a checkout's outcome is counted by, across every public payment form together (docs/design.md
 * SEC-12).
 */
enum CheckoutGuardSource: string
{
    /** The caller's address, an IPv6 one by its /64. */
    case Address = 'address';

    /** The email address the payer typed, kept only as a fingerprint. */
    case EmailAddress = 'emailAddress';

    /** The payment method, by the fingerprint its plugin gave, kept only as a fingerprint of that. */
    case PaymentMethod = 'paymentMethod';

    /** The single-purpose link the payment came through (PAY-24). */
    case Link = 'link';

    /** The event whose checkout it was. */
    case Event = 'event';

    /**
     * The words for one such source in an alert, which names no value.
     */
    public function words(): string
    {
        return match ($this) {
            self::Address => 'one address',
            self::EmailAddress => 'one email address',
            self::PaymentMethod => 'one payment method',
            self::Link => 'one payment link',
            self::Event => 'one event\'s checkout',
        };
    }

    /**
     * Whether the source's value is kept as it is and may be shown to an admin; an email address and a
     * method's fingerprint are kept only as a fingerprint, which names nothing.
     */
    public function shown(): bool
    {
        return match ($this) {
            self::Address, self::Link, self::Event => true,
            self::EmailAddress, self::PaymentMethod => false,
        };
    }
}
