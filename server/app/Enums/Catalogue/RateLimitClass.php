<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

use App\Contracts\RateLimits\MadeLimit;
use App\Enums\RefusalType;

/**
 * The rate limit classes (docs/design.md SEC-7, API-10): the catalogue `x-catalogues.rateLimitClasses`.
 *
 * An operation declares one on its route, and its limiter is the named Laravel limiter of the case's
 * value. The numbers are settings, never code. Each counts calls a minute, but one that says it counts
 * them a day or an hour. Each also counts failures, the calls answered with a refusal of a type that
 * fails ({@see RefusalType::isFailure()}), by the same source and a much lower number of its
 * own, in a minute whatever its calls' window.
 */
enum RateLimitClass: string
{
    /** Reading with no credential. */
    case PublicReading = 'publicReading';

    /** Writing with no credential. Counted also by the address a message would be sent to (SEC-14). */
    case PublicWriting = 'publicWriting';

    /**
     * Signing in, and exchanging and renewing tokens: every call that checks what a person typed, a
     * password, a code, a recovery code, a passkey's answer or a link pressed, and every call that asks a
     * link to be sent. Counted also by the account and by the address an emailed link goes to (SEC-20).
     * It limits the sign-in pages, the token address and a first-party frontend's operations of signing
     * in and of confirming.
     */
    case SignIn = 'signIn';

    /**
     * The steps of signing in on a first-party frontend that check nothing a person typed: beginning the
     * step after the first factor, opening an emailed link that landed, and asking the one-time code for
     * a browser signed in. Counted by source alone, apart from the sign-in class, so drawing a sign-in's
     * pages spends none of what the guesses at one address are held to, as the sign-in pages leave their
     * own drawing off it (SEC-7, SEC-63).
     */
    case SignInStep = 'signInStep';

    /** Public payment forms, counted together by the address (SEC-12): starting, completing and trying a checkout again. */
    case Checkout = 'checkout';

    /**
     * A signed-in person on their own records. A personal token is counted as a source of its own
     * (API-18). Counted also by a target where the operation names one, such as a search of the directory
     * or an address a message would go to (DIR-2, SEC-14).
     */
    case SignedInMember = 'signedInMember';

    /** Work done under a role's permission. Counted also by a target where the operation names one (SEC-14). */
    case Admin = 'admin';

    /** Operations made for integrations, such as a key's read of its own state (API-22, INT-14). */
    case Integration = 'integration';

    /** The access check a reader makes (ACC-8, ACC-25). */
    case AccessCheck = 'accessCheck';

    /** A plugin's outside system calling in (INT-9). */
    case IncomingNotification = 'incomingNotification';

    /**
     * A piece of hardware handing in its one-time set-up code for its key (R586). Counted by the address,
     * since the call brings no credential, and kept low, since it takes a guess at a code.
     */
    case HardwareSetUp = 'hardwareSetUp';

    /**
     * An instructor scheduling a class of a course they teach (EVT-11): counted for the person, a number
     * of classes made a day, since each publishes a class at once that opens doors and tools to whoever
     * registers. A move or a cancel an instructor makes at once of a class nobody is signed up for is asked
     * and counted against the same number by its own operation, whose route names another class; a request
     * that waits for an admin is neither refused for it nor counted. A call that makes nothing is not
     * counted.
     */
    case ClassScheduling = 'classScheduling';

    /**
     * Checking people in at a class (EVT-9, POR-12), by a tap on a name or a scan of the code a person
     * shows: counted for the person who checks them in, enough for a class walking in at once, and a
     * personal token apart from its person. A scanned code that belongs to nobody is also counted against
     * that person by the hour and by the day (ACC-25). Past either cap every scan of theirs is refused,
     * whoever's code it is, until the time is up, so guessing at codes stops there; a tap on a name still
     * checks a person in.
     */
    case CheckIn = 'checkIn';

    /**
     * An instructor making event walk-in codes at the door (EVT-40): counted for the person, a number of
     * codes made an hour, since each lets a person past what would stop them registering. A call that
     * makes no code is not counted.
     */
    case EventWalkInCode = 'eventWalkInCode';

    /**
     * What the limits of the class are counted by.
     *
     * @return list<CountedBy>
     */
    public function countedBy(): array
    {
        return match ($this) {
            self::PublicReading,
            self::SignInStep,
            self::IncomingNotification,
            self::HardwareSetUp => [CountedBy::Address],
            self::PublicWriting,
            self::SignIn,
            self::Checkout => [CountedBy::Address, CountedBy::Target],
            self::SignedInMember => [CountedBy::Person, CountedBy::Token, CountedBy::Target],
            self::Admin => [CountedBy::Person, CountedBy::Key, CountedBy::Target],
            self::Integration => [CountedBy::Key],
            self::AccessCheck => [CountedBy::Key, CountedBy::Target],
            self::ClassScheduling => [CountedBy::Person],
            self::CheckIn => [CountedBy::Person, CountedBy::Token],
            self::EventWalkInCode => [CountedBy::Person],
        };
    }

    /**
     * Whether the class counts what its operation makes rather than every call: the rate limit step asks
     * the limit and counts nothing, and the operation counts once it has made what it makes
     * ({@see MadeLimit}), so a call refused for any reason, a double booking
     * warned of among them, costs nothing.
     */
    public function countsWhatIsMade(): bool
    {
        return $this === self::ClassScheduling || $this === self::EventWalkInCode;
    }

    /**
     * Whether the class also caps the scanned codes that belong to nobody, counted against the caller by the
     * hour and by the day apart from its calls (ACC-25, EVT-9): past either cap every scan of the caller is
     * answered as over the limit, whoever's code it is, until the time is up.
     */
    public function capsUnknownCodes(): bool
    {
        return $this === self::CheckIn;
    }

    /**
     * Whether the class's failures are left to its operation and never asked or counted by the rate limit
     * step: the webhook door proves a call before any count is asked, and stores a proven call whatever the
     * count (SEC-26). Its calls are counted as any class's are.
     */
    public function countsFailuresInItsOperation(): bool
    {
        return $this === self::IncomingNotification;
    }

    /**
     * How long the class's window is, in seconds: a count lasts no longer from the moment it was made.
     *
     * @return int<1, max>
     */
    public function windowSeconds(): int
    {
        return match ($this) {
            self::ClassScheduling => 86_400,
            self::EventWalkInCode => 3_600,
            default => 60,
        };
    }
}
