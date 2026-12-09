<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;
use App\Support\Settings\SettingChecks;

/**
 * The settings the sign-in pages read (docs/design.md SEC-20, SEC-32, SEC-63, R28, R33), each a whole
 * number.
 *
 * Each type of link lives a number of seconds of its own: a sign-in or reset link minutes, a set-up
 * link days, an undo and the link that confirms an address for messages a week. The browser's session at the pages lives a year without a visit. A password has a least length and no rule about types of character: one length where the
 * password is the only factor, a shorter one where a second factor is always used (R28). Past a set
 * number of wrong passwords for one address from one source in a window, each makes that source's next
 * guess wait a short while, never longer than a set longest wait, so the address is never locked out;
 * past a day's ceiling of wrong passwords from all sources together, only a browser that has signed in
 * with the address checks a password there (SEC-63, R202, R240). Links emailed to one address are held
 * to a number an hour and a number a day, past which one link in each set interval still goes, whoever
 * asks, since it lands in the owner's mailbox (R240); a browser that has signed in with the address, to
 * a larger day's number of its own; and a signed-in browser's links to its person's own sign-in address,
 * to a day's number of their own (SEC-14, NTF-7). The links that confirm an address for messages are held
 * to a number a day for one person, and a person's own asks for a new sign-in address to a number a day
 * (SEC-14). A temporary password an admin set lasts a number of days (SEC-69).
 */
final class SignInPagesSettings
{
    /** How long an emailed sign-in link lives. */
    public const string SIGN_IN_LINK_SECONDS = 'signInLinkSeconds';

    /** How long a set-up link lives. */
    public const string SET_UP_LINK_SECONDS = 'setUpLinkSeconds';

    /** How long a reset link lives. */
    public const string RESET_LINK_SECONDS = 'passwordResetLinkSeconds';

    /** How long an emailed link for a reauthentication lives. */
    public const string REAUTHENTICATION_LINK_SECONDS = 'reauthenticationLinkSeconds';

    /** How long the link that confirms a new sign-in address lives. */
    public const string SIGN_IN_ADDRESS_LINK_SECONDS = 'signInAddressLinkSeconds';

    /**
     * The least length of a password that is the only factor. Raising it stops a shorter password from
     * signing in or proving until its holder chooses a new one from an emailed link (R99).
     */
    public const string PASSWORD_LEAST_LENGTH = 'passwordLeastLength';

    /**
     * The least length of a password beside a second factor. Raising it stops a shorter password from
     * signing in or proving until its holder chooses a new one from an emailed link (R99).
     */
    public const string PASSWORD_LEAST_LENGTH_WITH_SECOND_FACTOR = 'passwordLeastLengthWithSecondFactor';

    /** How long a person may undo their own change of sign-in address, from the old address (MEM-21, R95). */
    public const string SIGN_IN_ADDRESS_UNDO_SECONDS = 'signInAddressUndoSeconds';

    /**
     * How long a browser's session at the sign-in pages lives without a visit (R93): never less than a
     * sign-in session's greatest age, so a browser signed in there can give a reauthentication all its
     * sign-in session's life, and stays known to its person's address long after.
     */
    public const string SIGN_IN_PAGES_SESSION_SECONDS = 'signInPagesSessionSeconds';

    /** How long the link that confirms an address for messages lives. */
    public const string MESSAGE_ADDRESS_LINK_SECONDS = 'messageAddressLinkSeconds';

    /** How many wrong passwords for one address from one source in the window are checked with no wait. */
    public const string WRONG_PASSWORDS_BEFORE_SLOWING = 'wrongPasswordsBeforeSlowing';

    /** The longest wait, in seconds, a wrong password past them makes the next guess at the address wait out. */
    public const string WRONG_PASSWORD_LONGEST_WAIT_SECONDS = 'wrongPasswordLongestWaitSeconds';

    /** How many wrong passwords for one address, from all sources together, a day allows before only a known browser's are checked. */
    public const string WRONG_PASSWORDS_PER_ADDRESS_PER_DAY = 'wrongPasswordsPerAddressPerDay';

    /** How many links an hour may be emailed to one address at strangers' asking. */
    public const string LINKS_TO_ADDRESS_PER_HOUR = 'signInLinksToAddressPerHour';

    /** How many links a day may be emailed to one address at strangers' asking. */
    public const string LINKS_TO_ADDRESS_PER_DAY = 'signInLinksToAddressPerDay';

    /** How many links a day one browser that has signed in with an address may have emailed to it. */
    public const string LINKS_FROM_KNOWN_BROWSER_PER_DAY = 'signInLinksFromKnownBrowserPerDay';

    /** How many links that confirm an address for messages one person may ask for in a day, sent or not. */
    public const string MESSAGE_ADDRESS_LINKS_PER_PERSON_PER_DAY = 'messageAddressLinksPerPersonPerDay';

    /**
     * Past an address's hour's or day's number of links, the seconds of each interval in which one link
     * still goes to it, whoever asks (R240).
     */
    public const string LINK_LAST_WAY_INTERVAL_SECONDS = 'signInLinkLastWayIntervalSeconds';

    /** How many links a day one signed-in browser may have emailed to its person's own sign-in address. */
    public const string LINKS_TO_OWN_ADDRESS_PER_DAY = 'signInLinksToOwnAddressPerDay';

    /** How many times a day a person may ask, from the security page, to move their sign-in address to a new one. */
    public const string OWN_SIGN_IN_ADDRESS_ASKS_PER_DAY = 'ownSignInAddressAsksPerDay';

    /** How many days a temporary password an admin set lasts, from 1 to 30 (SEC-69). */
    public const string TEMPORARY_PASSWORD_DAYS = 'temporaryPasswordDays';

    /** Each setting's default and its least value. */
    private const array VALUES = [
        self::SIGN_IN_LINK_SECONDS => [900, 60],
        self::SET_UP_LINK_SECONDS => [259_200, 600],
        self::RESET_LINK_SECONDS => [900, 60],
        self::REAUTHENTICATION_LINK_SECONDS => [600, 60],
        self::SIGN_IN_ADDRESS_LINK_SECONDS => [86_400, 600],
        self::SIGN_IN_ADDRESS_UNDO_SECONDS => [604_800, 600],
        self::MESSAGE_ADDRESS_LINK_SECONDS => [604_800, 600],
        self::SIGN_IN_PAGES_SESSION_SECONDS => [31_536_000, 3_600],
        self::PASSWORD_LEAST_LENGTH => [8, 8],
        self::PASSWORD_LEAST_LENGTH_WITH_SECOND_FACTOR => [8, 8],
        self::WRONG_PASSWORDS_BEFORE_SLOWING => [5, 1],
        self::WRONG_PASSWORD_LONGEST_WAIT_SECONDS => [30, 1],
        self::WRONG_PASSWORDS_PER_ADDRESS_PER_DAY => [100, 1],
        self::LINKS_TO_ADDRESS_PER_HOUR => [10, 1],
        self::LINKS_TO_ADDRESS_PER_DAY => [20, 1],
        self::LINKS_FROM_KNOWN_BROWSER_PER_DAY => [50, 1],
        self::MESSAGE_ADDRESS_LINKS_PER_PERSON_PER_DAY => [5, 1],
        self::LINK_LAST_WAY_INTERVAL_SECONDS => [900, 60],
        self::LINKS_TO_OWN_ADDRESS_PER_DAY => [50, 1],
        self::OWN_SIGN_IN_ADDRESS_ASKS_PER_DAY => [5, 1],
        self::TEMPORARY_PASSWORD_DAYS => [7, 1],
    ];

    /**
     * The settings the sign-in pages declare.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        $declarations = [];
        foreach (self::VALUES as $name => [$default]) {
            $declarations[] = new SettingDeclaration($name, SettingType::Integer, $default);
        }

        return $declarations;
    }

    /**
     * What each setting must be beyond its type, by name.
     *
     * @return array<string, \Closure(string|int|bool|array<array-key, mixed>): ?string>
     */
    public static function checks(): array
    {
        $checks = [];
        foreach (self::VALUES as $name => [, $least]) {
            $checks[$name] = SettingChecks::atLeast($least);
        }
        // A temporary password is a credential someone else knows: it lasts a month at most (SEC-69).
        $checks[self::TEMPORARY_PASSWORD_DAYS] = SettingChecks::between(1, 30);

        return $checks;
    }
}
