<?php

declare(strict_types=1);

namespace App\Support\IntegrationKeys;

use App\Enums\SettingType;
use App\Support\RateLimits\IpAddress;
use App\Support\RateLimits\IpRange;
use App\Support\SettingDeclaration;
use Closure;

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
 *
 * The building's network (SEC-60): the addresses and ranges a key that names it works from, at most
 * {@see MOST_BUILDING_NETWORK_RANGES}, each as `192.0.2.1/24` or a single address. The list starts
 * empty, so no such key works until someone names the network on purpose, and it is not emptied while a
 * working key names it.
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

    /** The addresses and ranges of the building's own network: a list of text. */
    public const string BUILDING_NETWORK_RANGES = 'buildingNetworkRanges';

    /** The most entries the building's network may list. */
    public const int MOST_BUILDING_NETWORK_RANGES = 32;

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
            new SettingDeclaration(self::BUILDING_NETWORK_RANGES, SettingType::Structured, []),
        ];
    }

    /**
     * The check of the building's network: a list of at most {@see MOST_BUILDING_NETWORK_RANGES} texts,
     * each an address or a range of addresses, and not emptied while a working key may be used from it, so
     * that no door stops for it.
     *
     * @param  Closure(): bool  $named  Whether a working key may be used from the building's network now.
     * @return Closure(string|int|bool|array<array-key, mixed>): ?string
     */
    public static function buildingNetworkCheck(Closure $named): Closure
    {
        return static function (string|int|bool|array $value) use ($named): ?string {
            if ($value === [] && $named()) {
                return 'The building network can\'t be emptied while a working key may be used from it. Change or revoke those keys first.';
            }
            if (! is_array($value) || ! array_is_list($value) || count($value) > self::MOST_BUILDING_NETWORK_RANGES) {
                return 'This setting is a list of at most '.self::MOST_BUILDING_NETWORK_RANGES.' IP addresses or ranges.';
            }
            foreach ($value as $range) {
                if (! is_string($range) || IpRange::parse($range) === null) {
                    return 'Each entry is an IP address or a range of them, such as 192.0.2.1/24.';
                }
            }

            return null;
        };
    }

    /**
     * The ranges of the building's network a setting's value lists, leaving out what is not a range.
     *
     * @param  array<array-key, mixed>  $value  The setting's value.
     * @return list<IpRange>
     */
    public static function buildingNetwork(array $value): array
    {
        $ranges = [];
        foreach ($value as $text) {
            $range = is_string($text) ? IpRange::parse($text) : null;
            if ($range !== null) {
                $ranges[] = $range;
            }
        }

        return $ranges;
    }

    /**
     * Whether an address is inside a range of the building's network.
     *
     * @param  array<array-key, mixed>  $value  The setting's value.
     * @param  string  $text  The address, canonical, or the word for a connection's that is not a network address.
     */
    public static function insideBuilding(array $value, string $text): bool
    {
        $address = IpAddress::parse($text);
        if ($address === null) {
            return false;
        }
        foreach (self::buildingNetwork($value) as $range) {
            if ($range->contains($address)) {
                return true;
            }
        }

        return false;
    }
}
