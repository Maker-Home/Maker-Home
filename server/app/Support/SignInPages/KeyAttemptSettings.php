<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;
use App\Support\Settings\SettingChecks;

/**
 * The numbers a first-party frontend's key is held to whatever it states (docs/design.md SEC-28, SEC-63),
 * each a whole number: the password checks it passes on a minute, and the sign-in and reset links it asks
 * an hour, each for browsers not yet known to the address typed. A frontend's key states the browser's
 * address, so every count by source is in its holder's hands; these are counted by the key itself. Each
 * is set well above what the people of one organization signing in do, so reaching one is a sign of a
 * key in the wrong hands, and alerts.
 */
final class KeyAttemptSettings
{
    /** How many password checks a minute one frontend's key may pass on for browsers not known to the address typed. */
    public const string PASSWORD_CHECKS_PER_MINUTE = 'frontendKeyPasswordChecksPerMinute';

    /** How many sign-in and reset links an hour one frontend's key may ask for browsers not known to the address typed. */
    public const string LINK_REQUESTS_PER_HOUR = 'frontendKeyLinkRequestsPerHour';

    /** Each setting's default and its least value. */
    private const array VALUES = [
        self::PASSWORD_CHECKS_PER_MINUTE => [120, 1],
        self::LINK_REQUESTS_PER_HOUR => [300, 1],
    ];

    /**
     * The settings declared.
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
