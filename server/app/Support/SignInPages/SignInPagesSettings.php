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
 * Each kind of link lives a number of seconds of its own: a sign-in or reset link minutes, a set-up
 * link days, an undo and the link that confirms an address for messages a week. The browser's session at the pages lives a year without a visit. A password has a least length and no rule about kinds of character: one length where the
 * password is the only factor, a shorter one where a second factor is always used (R28). Past a set
 * number of wrong passwords for one address in a window, each makes the next guess wait a short while,
 * never longer than a set longest wait, so the address is never locked out (SEC-63, R202).
 */
final class SignInPagesSettings
{
    /** How long an emailed sign-in link lives. */
    public const string SIGN_IN_LINK_SECONDS = 'signInLinkSeconds';

    /** How long a set-up link lives. */
    public const string SET_UP_LINK_SECONDS = 'setUpLinkSeconds';

    /** How long a reset link lives. */
    public const string RESET_LINK_SECONDS = 'passwordResetLinkSeconds';

    /** How long an emailed link for a fresh proof lives. */
    public const string FRESH_PROOF_LINK_SECONDS = 'freshProofLinkSeconds';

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
     * sign-in session's greatest age, so a browser signed in there can give a fresh proof all its
     * sign-in session's life, and stays known to its person's address long after.
     */
    public const string SIGN_IN_PAGES_SESSION_SECONDS = 'signInPagesSessionSeconds';

    /** How long the link that confirms an address for messages lives. */
    public const string MESSAGE_ADDRESS_LINK_SECONDS = 'messageAddressLinkSeconds';

    /** How many wrong passwords for one address in the window are checked with no wait. */
    public const string WRONG_PASSWORDS_BEFORE_SLOWING = 'wrongPasswordsBeforeSlowing';

    /** The longest wait, in seconds, a wrong password past them makes the next guess at the address wait out. */
    public const string WRONG_PASSWORD_LONGEST_WAIT_SECONDS = 'wrongPasswordLongestWaitSeconds';

    /** Each setting's default and its least value. */
    private const array VALUES = [
        self::SIGN_IN_LINK_SECONDS => [900, 60],
        self::SET_UP_LINK_SECONDS => [259_200, 600],
        self::RESET_LINK_SECONDS => [900, 60],
        self::FRESH_PROOF_LINK_SECONDS => [600, 60],
        self::SIGN_IN_ADDRESS_LINK_SECONDS => [86_400, 600],
        self::SIGN_IN_ADDRESS_UNDO_SECONDS => [604_800, 600],
        self::MESSAGE_ADDRESS_LINK_SECONDS => [604_800, 600],
        self::SIGN_IN_PAGES_SESSION_SECONDS => [31_536_000, 3_600],
        self::PASSWORD_LEAST_LENGTH => [8, 8],
        self::PASSWORD_LEAST_LENGTH_WITH_SECOND_FACTOR => [8, 8],
        self::WRONG_PASSWORDS_BEFORE_SLOWING => [5, 1],
        self::WRONG_PASSWORD_LONGEST_WAIT_SECONDS => [30, 1],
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

        return $checks;
    }
}
