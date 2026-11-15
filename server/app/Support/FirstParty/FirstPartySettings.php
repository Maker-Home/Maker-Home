<?php

declare(strict_types=1);

namespace App\Support\FirstParty;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the first-party step, by name, with their defaults (docs/design.md SEC-7, SEC-63).
 * One number: how many browsers' sessions one frontend's key may keep in a minute, set well above honest
 * use, since each person who begins to sign in on a frontend opens one. A key past it is a key in other
 * hands, or a frontend gone wrong: it alerts. From an address new to the key a call that would open one
 * more then waits; from the frontend's own server, where the key is established, none is refused, so
 * nobody can pull it to lock a site's browsers out.
 */
final class FirstPartySettings
{
    /** How many browsers' sessions one frontend's key may keep a minute. */
    public const string BROWSERS_PER_KEY_PER_MINUTE = 'firstPartyBrowsersPerKeyPerMinute';

    /** The browsers one key may open a minute until the setting is changed. */
    public const int DEFAULT_BROWSERS_PER_KEY_PER_MINUTE = 600;

    /**
     * Every setting of the step, as it is declared.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::BROWSERS_PER_KEY_PER_MINUTE, SettingType::Integer, self::DEFAULT_BROWSERS_PER_KEY_PER_MINUTE),
        ];
    }
}
