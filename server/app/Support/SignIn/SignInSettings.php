<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;
use App\Support\Settings\SettingChecks;

/**
 * The settings the sign-in part reads (docs/design.md SEC-21, API-15, API-18, SEC-59, SEC-7, R27, R52):
 * numbers of seconds, and one number of calls a minute.
 *
 * A token lasts a short time and is renewed. A renewal value lasts as long as a session may sit idle,
 * so the idle limit is its life (SEC-21). A session also ends at its greatest age. A role's powers last
 * a set time after the second factor and a shorter time idle (R27). A personal token's life is read
 * when it is made (R52). A recent fresh proof is one given within its setting, and a proof asked for
 * can be given within its own. The one-time code's ten minutes are Passport's and not a setting (R53).
 * The token address counts a registered client's calls from one address by a number of its own, since
 * every code and renewal of everyone signed in through a frontend comes from that frontend's address.
 */
final class SignInSettings
{
    /** How long a token lasts before the client renews it. */
    public const string TOKEN_SECONDS = 'signInTokenSeconds';

    /** How long a session may sit idle, and so how long a renewal value lasts. */
    public const string IDLE_SECONDS = 'signInIdleSeconds';

    /** The greatest age of a browser's session, used or not. */
    public const string GREATEST_AGE_SECONDS = 'signInGreatestAgeSeconds';

    /** How long a role's powers last after the second factor was proven. */
    public const string ROLE_POWERS_SECONDS = 'rolePowersSeconds';

    /** How long a role's powers last idle. */
    public const string ROLE_POWERS_IDLE_SECONDS = 'rolePowersIdleSeconds';

    /** How long a personal token lasts from when it is made. */
    public const string PERSONAL_TOKEN_SECONDS = 'personalTokenSeconds';

    /** How long ago a proof may have been given to count as recent, or to be used for its one call. */
    public const string FRESH_PROOF_SECONDS = 'freshProofSeconds';

    /** How long a proof asked for may wait to be given. */
    public const string FRESH_PROOF_REQUEST_SECONDS = 'freshProofRequestSeconds';

    /** How many calls a registered client may make to the token address from one address a minute (SEC-7). */
    public const string TOKEN_ADDRESS_PER_CLIENT = 'rateLimitTokenAddressPerClientPerMinute';

    /** The calls a client may make there a minute until the setting is changed: one frontend's whole use. */
    public const int DEFAULT_TOKEN_ADDRESS_PER_CLIENT = 600;

    /** Each setting's default and its least value. */
    private const array SECONDS = [
        self::TOKEN_SECONDS => [900, 60],
        self::IDLE_SECONDS => [2_592_000, 600],
        self::GREATEST_AGE_SECONDS => [7_776_000, 3_600],
        self::ROLE_POWERS_SECONDS => [43_200, 300],
        self::ROLE_POWERS_IDLE_SECONDS => [1_800, 60],
        self::PERSONAL_TOKEN_SECONDS => [7_776_000, 3_600],
        self::FRESH_PROOF_SECONDS => [300, 30],
        self::FRESH_PROOF_REQUEST_SECONDS => [600, 60],
    ];

    /**
     * The settings this part declares.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        $declarations = [];
        foreach (self::SECONDS as $name => [$default]) {
            $declarations[] = new SettingDeclaration($name, SettingType::Integer, $default);
        }
        $declarations[] = new SettingDeclaration(self::TOKEN_ADDRESS_PER_CLIENT, SettingType::Integer, self::DEFAULT_TOKEN_ADDRESS_PER_CLIENT);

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
        foreach (self::SECONDS as $name => [, $least]) {
            $checks[$name] = SettingChecks::atLeast($least);
        }
        $checks[self::TOKEN_ADDRESS_PER_CLIENT] = SettingChecks::atLeast(1);

        return $checks;
    }
}
