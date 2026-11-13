<?php

declare(strict_types=1);

namespace App\Support\System;

use App\Enums\SettingType;
use App\Enums\System\LogLevel;
use App\Support\SettingDeclaration;

/**
 * The settings of the system part (docs/design.md OPS-9, LOG-4, LOG-6): what the organization calls
 * itself and how it counts time and money, and the stored log's level and how long it is kept.
 *
 * Nothing about the organization is a default: a fresh install has a plain placeholder for its name, the
 * zone of UTC, and the currency code ISO 4217 keeps for no currency, until a system admin sets them.
 */
final class SystemSettings
{
    /** What the organization calls itself. */
    public const string ORGANIZATION_NAME = 'organizationName';

    /** The name until it is set: a placeholder that names nobody. */
    public const string DEFAULT_ORGANIZATION_NAME = 'Organization name';

    /** The IANA time zone times are shown in. */
    public const string ORGANIZATION_TIME_ZONE = 'organizationTimeZone';

    /** The zone until it is set. */
    public const string DEFAULT_ORGANIZATION_TIME_ZONE = 'Etc/UTC';

    /** The ISO 4217 code money is counted in. */
    public const string ORGANIZATION_CURRENCY = 'organizationCurrency';

    /** The code until it is set: ISO 4217's code for no currency. */
    public const string DEFAULT_ORGANIZATION_CURRENCY = 'XXX';

    /** The lowest level the stored log keeps (LOG-4). */
    public const string STORED_LOG_LEVEL = 'storedLogLevel';

    /** The stored log's level until it is set. */
    public const string DEFAULT_STORED_LOG_LEVEL = 'info';

    /** How many days a stored log line is kept (LOG-6). */
    public const string STORED_LOG_KEEP_DAYS = 'storedLogKeepDays';

    /** The days kept until it is set: long enough to look into what is reported weeks later. */
    public const int DEFAULT_STORED_LOG_KEEP_DAYS = 90;

    /** The longest name an organization is given. */
    private const int NAME_MAX_LENGTH = 200;

    /**
     * Every setting of the part, as it is declared.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::ORGANIZATION_NAME, SettingType::Text, self::DEFAULT_ORGANIZATION_NAME),
            new SettingDeclaration(self::ORGANIZATION_TIME_ZONE, SettingType::Text, self::DEFAULT_ORGANIZATION_TIME_ZONE),
            new SettingDeclaration(self::ORGANIZATION_CURRENCY, SettingType::Text, self::DEFAULT_ORGANIZATION_CURRENCY),
            new SettingDeclaration(self::STORED_LOG_LEVEL, SettingType::Text, self::DEFAULT_STORED_LOG_LEVEL),
            new SettingDeclaration(self::STORED_LOG_KEEP_DAYS, SettingType::Integer, self::DEFAULT_STORED_LOG_KEEP_DAYS),
        ];
    }

    /**
     * What each setting must be beyond its type, by name: given a value, what is wrong with it, or null.
     *
     * @return array<string, \Closure(string|int|bool|array<array-key, mixed>): ?string>
     */
    public static function checks(): array
    {
        return [
            self::ORGANIZATION_NAME => static fn (string|int|bool|array $name): ?string => is_string($name) && trim($name) !== '' && mb_strlen($name) <= self::NAME_MAX_LENGTH
                ? null : 'A name is from 1 to '.self::NAME_MAX_LENGTH.' characters.',
            self::ORGANIZATION_TIME_ZONE => static fn (string|int|bool|array $zone): ?string => in_array($zone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)
                ? null : 'This is not an IANA time zone, such as America/New_York.',
            self::ORGANIZATION_CURRENCY => static fn (string|int|bool|array $code): ?string => is_string($code) && preg_match('/^[A-Z]{3}$/', $code) === 1
                ? null : 'A currency is its three-letter ISO 4217 code, such as USD.',
            self::STORED_LOG_LEVEL => static fn (string|int|bool|array $level): ?string => is_string($level) && LogLevel::tryFrom($level) !== null
                ? null : 'The level is debug, info, warning or error.',
            self::STORED_LOG_KEEP_DAYS => static fn (string|int|bool|array $days): ?string => is_int($days) && $days >= 1
                ? null : 'Lines are kept for at least one day.',
        ];
    }
}
