<?php

declare(strict_types=1);

namespace App\Enums\RateLimits;

/**
 * The refusals and the unusual uses the security events count (docs/design.md SEC-28): what type of event
 * each counted one is.
 */
enum SecurityEventType: string
{
    /** A caller over a rate limit (SEC-7); the row's window is the wait the limiter gave. */
    case OverLimit = 'overLimit';

    /** A credential that was sent and is unknown, ended or run out. */
    case BadCredential = 'badCredential';

    /** A request from a blocked address (SEC-7). */
    case AddressBlocked = 'addressBlocked';

    /** A wrong password typed on a sign-in page, counted by the caller's address (SEC-28, AUD-3). */
    case WrongPassword = 'wrongPassword';

    /**
     * A wrong password typed for one sign-in address, counted by the address's fingerprint and never the
     * address, whatever address the guesses come from (SEC-28): guessing at one account from many sources.
     */
    case WrongPasswordForAddress = 'wrongPasswordForAddress';

    /** An integration key calling from an address it has not called from before (SEC-28). */
    case KeyNewAddress = 'keyNewAddress';

    /**
     * An integration key refused for calling from outside the networks it may be used from (API-22,
     * SEC-60), counted against the key and the address it was held to: the key does not work from there.
     */
    case KeyAddressNotAllowed = 'keyAddressNotAllowed';

    /**
     * A working integration key refused over plain HTTP (SEC-68), counted against the key and the
     * connection's address: the key crossed the network in the clear, so replace it.
     */
    case PlainHttpRefused = 'plainHttpRefused';

    /** A caller the permission function refused an operation (SEC-28), counted against the caller. */
    case PermissionRefused = 'permissionRefused';

    /** An integration key whose calls on a day were far above its own recent days (SEC-28, PRM-12). */
    case KeyUnusualVolume = 'keyUnusualVolume';

    // Signing in on a frontend.

    /**
     * A frontend's key past its number of password checks a minute made for browsers not yet known to the
     * address typed (SEC-28, SEC-63): checks it passes on from a connection address new to it are refused
     * until the minute is over, those from the frontend's own server go on, and a known browser goes on.
     */
    case KeyPasswordChecksOverLimit = 'keyPasswordChecksOverLimit';

    /**
     * A frontend's key past its number of sign-in and reset links an hour asked for browsers not yet known
     * to the address typed (SEC-28, SEC-63): such requests from a connection address new to it are refused
     * until the hour is over but for each address's one link an interval, those from the frontend's own
     * server go on, and a known browser goes on.
     */
    case KeyLinkRequestsOverLimit = 'keyLinkRequestsOverLimit';

    /**
     * A frontend's key past its number of browsers' sessions opened a minute (SEC-28, SEC-63): a call
     * through it that names no browser is refused until the minute is over.
     */
    case KeyBrowsersOverLimit = 'keyBrowsersOverLimit';

    /**
     * A first-party frontend's key, which passes on what people type to sign in, still working after its
     * maker is gone, suspended or no longer holds every permission it was given (SEC-28, API-17): it goes
     * on working, so that nobody is locked out, and is counted once, naming the key, for a current system
     * admin to make a new key and revoke this one.
     */
    case MarkedKeyOutlivesMaker = 'markedKeyOutlivesMaker';

    // Failing again and again.

    /**
     * A source reaching its class's failure limit (SEC-7, SEC-28): counted once, at the failure that
     * reaches the number, naming the class, what the source is counted by and its subject, as a limit's
     * row does, and nothing the caller sent; the refusals that follow in the minute are counted as over
     * the class's limit.
     */
    case FailureLimitReached = 'failureLimitReached';

    // Checking a challenge.

    /**
     * A public checkout refused because the answer to its challenge could not be checked: the challenge
     * plugin's service could not be reached, failed, or refused the plugin's key (SEC-12, SEC-15). Written
     * once a minute while it lasts, against the challenge's form, and nothing the caller sent: public
     * checkout takes no payment that asks a challenge until it can be checked again.
     */
    case ChallengeNotChecked = 'challengeNotChecked';

    /**
     * What a person reads for the type: the start of the title of an item of the security events queue.
     */
    public function words(): string
    {
        return match ($this) {
            self::OverLimit => 'Too many attempts',
            self::BadCredential => 'A sign-in or key that was not accepted',
            self::AddressBlocked => 'Tried from a blocked IP address',
            self::WrongPassword => 'Wrong passwords from one IP address',
            self::WrongPasswordForAddress => 'Wrong passwords for one sign-in email',
            self::KeyNewAddress => 'A key used from a new IP address',
            self::KeyAddressNotAllowed => 'A key used from an IP address it may not call from',
            self::PlainHttpRefused => 'A key sent over plain HTTP',
            self::PermissionRefused => 'Tried something without permission',
            self::KeyUnusualVolume => 'A key far busier than usual',
            self::KeyPasswordChecksOverLimit => 'A site checked too many passwords',
            self::KeyLinkRequestsOverLimit => 'A site asked for too many sign-in links',
            self::KeyBrowsersOverLimit => 'A site opened too many sign-ins',
            self::MarkedKeyOutlivesMaker => 'A sign-in site\'s key whose maker can no longer back it',
            self::FailureLimitReached => 'Too many failed attempts',
            self::ChallengeNotChecked => 'Payments refused: the check that a payer is a person could not be checked',
        };
    }
}
