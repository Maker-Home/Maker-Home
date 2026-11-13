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
 * link days. A password has a least length and no rule about kinds of character: one length where the
 * password is the only factor, a shorter one where a second factor is always used (R28). Wrong
 * passwords for one address slow its answers down once there have been more than a set number in a
 * window, and never lock the address out (SEC-63).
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

    /** The least length of a password that is the only factor. */
    public const string PASSWORD_LEAST_LENGTH = 'passwordLeastLength';

    /** The least length of a password beside a second factor. */
    public const string PASSWORD_LEAST_LENGTH_WITH_SECOND_FACTOR = 'passwordLeastLengthWithSecondFactor';

    /** How many wrong passwords for one address in the window are answered at full speed. */
    public const string WRONG_PASSWORDS_BEFORE_SLOWING = 'wrongPasswordsBeforeSlowing';

    /** Each setting's default and its least value. */
    private const array VALUES = [
        self::SIGN_IN_LINK_SECONDS => [900, 60],
        self::SET_UP_LINK_SECONDS => [259_200, 600],
        self::RESET_LINK_SECONDS => [900, 60],
        self::FRESH_PROOF_LINK_SECONDS => [600, 60],
        self::SIGN_IN_ADDRESS_LINK_SECONDS => [86_400, 600],
        self::PASSWORD_LEAST_LENGTH => [15, 8],
        self::PASSWORD_LEAST_LENGTH_WITH_SECOND_FACTOR => [8, 8],
        self::WRONG_PASSWORDS_BEFORE_SLOWING => [5, 1],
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
