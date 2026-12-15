<?php

declare(strict_types=1);

namespace App\Enums\CheckoutGuard;

/**
 * What a checkout is counted by (docs/design.md SEC-12): each of the sources of one attempt, and every
 * public form together.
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

    /** The session whose checkout it was. */
    case Event = 'event';

    /** The signed-in person paying their own invoice, by their public id. */
    case Payer = 'payer';

    /** Every public form together: each public checkout is counted here once, whatever its sources. */
    case AllTogether = 'allTogether';

    /** The one key the count of every public form together is kept under. */
    public const string ALL_TOGETHER_KEY = 'all';

    /**
     * The words for one such source in a log line or a reason, which name no value.
     */
    public function words(): string
    {
        return match ($this) {
            self::Address => 'one address',
            self::EmailAddress => 'one email address',
            self::PaymentMethod => 'one payment method',
            self::Link => 'one payment link',
            self::Event => 'one event\'s checkout',
            self::Payer => 'one signed-in payer',
            self::AllTogether => 'every public form together',
        };
    }

    /**
     * Whether the source's value is kept as it is and may be shown to an admin as it is. An email address
     * and a method's fingerprint are kept only as a fingerprint, which names nothing; a payer is named as
     * a person, and only to a caller who may be given that person; every public form together has no value.
     */
    public function shown(): bool
    {
        return match ($this) {
            self::Address, self::Link, self::Event => true,
            self::EmailAddress, self::PaymentMethod, self::Payer, self::AllTogether => false,
        };
    }

    /**
     * Whether reaching the number for one source refuses the attempts that come from it. A method's
     * fingerprint is known only at the outcome, so it cannot hold a start; no event exists yet whose
     * payers it could hold; and every public form together is held by the challenge and the pause.
     */
    public function holdsItsOwn(): bool
    {
        return match ($this) {
            self::Address, self::EmailAddress, self::Link, self::Payer => true,
            self::PaymentMethod, self::Event, self::AllTogether => false,
        };
    }
}
