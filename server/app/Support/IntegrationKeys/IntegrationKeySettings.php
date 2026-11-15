<?php

declare(strict_types=1);

namespace App\Support\IntegrationKeys;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the integration keys part (docs/design.md SEC-28, PRM-12, D154).
 *
 * How many days a row of `key_addresses`, a key's calls from one address on one day, is kept, which is
 * how long an address a key called from is remembered (SEC-28, R136): a call from it after that is a call
 * from a new address. The daily purge removes older rows, but never a key's rows of its newest day or of
 * its first, and never a row the alert on volume still reads, whatever this setting says.
 *
 * The alert on a volume far from a key's norm: how many of a key's days before the day judged make its
 * norm, at least {@see LEAST_HISTORY_DAYS}; and the factor by which a day's calls must pass that norm
 * to be counted as a security event.
 *
 * How many minutes a demonstration lasts where the admin who sets it gives no end (R576): from one
 * minute to a day, the furthest ahead any demonstration's end is set.
 */
final readonly class IntegrationKeySettings
{
    /** How many days an address row is kept. */
    public const string ADDRESS_KEEP_DAYS = 'keyAddressKeepDays';

    /** The days until the setting is changed. */
    public const int DEFAULT_ADDRESS_KEEP_DAYS = 90;

    /** How many days before the day judged make a key's norm. */
    public const string VOLUME_HISTORY_DAYS = 'keyVolumeHistoryDays';

    /** The days until the setting is changed. */
    public const int DEFAULT_VOLUME_HISTORY_DAYS = 28;

    /** The fewest days of history a key needs before its volume is judged at all. */
    public const int LEAST_HISTORY_DAYS = 7;

    /** How many times its norm a key's calls on a day must pass to raise the alert. */
    public const string VOLUME_FACTOR = 'keyVolumeFactor';

    /** The factor until the setting is changed. */
    public const int DEFAULT_VOLUME_FACTOR = 10;

    /** The least factor the setting takes: below it an ordinary busy day would alert. */
    public const int LEAST_VOLUME_FACTOR = 2;

    /** How many minutes a demonstration lasts where its end is not given. */
    public const string DEMONSTRATION_MINUTES = 'keyDemonstrationMinutes';

    /** The minutes until the setting is changed: two hours. */
    public const int DEFAULT_DEMONSTRATION_MINUTES = 120;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::ADDRESS_KEEP_DAYS, SettingType::Integer, self::DEFAULT_ADDRESS_KEEP_DAYS),
            new SettingDeclaration(self::VOLUME_HISTORY_DAYS, SettingType::Integer, self::DEFAULT_VOLUME_HISTORY_DAYS),
            new SettingDeclaration(self::VOLUME_FACTOR, SettingType::Integer, self::DEFAULT_VOLUME_FACTOR),
            new SettingDeclaration(self::DEMONSTRATION_MINUTES, SettingType::Integer, self::DEFAULT_DEMONSTRATION_MINUTES),
        ];
    }
}
