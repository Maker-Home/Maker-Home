<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * The rate limit classes (docs/design.md SEC-7, API-10): the catalogue `x-catalogues.rateLimitClasses`.
 *
 * An operation declares one on its route, and its limiter is the named Laravel limiter of the case's
 * value. The numbers are settings, never code.
 */
enum RateLimitClass: string
{
    /** Reading with no credential. */
    case PublicReading = 'publicReading';

    /** Writing with no credential. Counted also by the address a message would be sent to (SEC-14). */
    case PublicWriting = 'publicWriting';

    /**
     * Signing in, and exchanging and renewing tokens. Counted also by the account and by the address an
     * emailed link goes to (SEC-20). No operation in this file uses it: it limits the sign-in pages and
     * the token address.
     */
    case SignIn = 'signIn';

    /** Public payment forms, counted together (SEC-12). No operation in this file uses it. */
    case Checkout = 'checkout';

    /**
     * A signed-in person on their own records. A personal token is counted as a source of its own
     * (API-18). Counted also by a target where the operation names one, such as a search of the directory
     * or an address a message would go to (DIR-2, SEC-14).
     */
    case SignedInMember = 'signedInMember';

    /** Work done under a role's permission. Counted also by a target where the operation names one (SEC-14). */
    case Admin = 'admin';

    /** Operations made for integrations. No operation in this file uses it. */
    case Integration = 'integration';

    /** The access check a reader makes (ACC-25). No operation in this file uses it. */
    case AccessCheck = 'accessCheck';

    /** A provider's outside system calling in (INT-9). */
    case IncomingNotification = 'incomingNotification';

    /**
     * What the limits of the class are counted by.
     *
     * @return list<CountedBy>
     */
    public function countedBy(): array
    {
        return match ($this) {
            self::PublicReading,
            self::IncomingNotification => [CountedBy::Address],
            self::PublicWriting,
            self::SignIn,
            self::Checkout => [CountedBy::Address, CountedBy::Target],
            self::SignedInMember => [CountedBy::Person, CountedBy::Token, CountedBy::Target],
            self::Admin => [CountedBy::Person, CountedBy::Key, CountedBy::Target],
            self::Integration => [CountedBy::Key],
            self::AccessCheck => [CountedBy::Key, CountedBy::Target],
        };
    }
}
