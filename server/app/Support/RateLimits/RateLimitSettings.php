<?php

declare(strict_types=1);

namespace App\Support\RateLimits;

use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the rate limits part, by name, with their defaults (docs/design.md SEC-7, SEC-28,
 * SEC-54). The numbers of every limit are settings, never code: one setting a class for its sources, and
 * one more for a class that is also counted by target. Each counts calls a minute.
 */
final class RateLimitSettings
{
    /** The header the front gives the caller's address in, believed only on the connector's listener. */
    public const string FRONT_ADDRESS_HEADER = 'frontAddressHeader';

    /**
     * The front's header until the setting is changed: none, so nothing a request carries is believed for
     * the caller until the header of the front in use is set on purpose. A default naming one front's
     * header would let a caller choose their own address through any other front that passes a header of
     * that name on unchanged.
     */
    public const string DEFAULT_FRONT_ADDRESS_HEADER = '';

    /** How many refused credentials one address may send a minute (SEC-7, SEC-28). */
    public const string BAD_CREDENTIAL_PER_MINUTE = 'rateLimitBadCredentialPerMinute';

    /** The refused credentials one address may send a minute until the setting is changed. */
    public const int DEFAULT_BAD_CREDENTIAL_PER_MINUTE = 10;

    /** How many days a security event is kept after it was last counted. */
    public const string SECURITY_EVENT_KEEP_DAYS = 'securityEventKeepDays';

    /** The days a security event is kept until the setting is changed. */
    public const int DEFAULT_SECURITY_EVENT_KEEP_DAYS = 90;

    /**
     * The name of a class's setting for one source a minute.
     *
     * @param  RateLimitClass  $class  The class.
     */
    public static function perSource(RateLimitClass $class): string
    {
        return 'rateLimit'.ucfirst($class->value).'PerMinute';
    }

    /**
     * The name of a class's setting for one target a minute.
     *
     * @param  RateLimitClass  $class  A class counted by target.
     */
    public static function perTarget(RateLimitClass $class): string
    {
        return 'rateLimit'.ucfirst($class->value).'PerTargetPerMinute';
    }

    /**
     * Every setting of the part, as it is declared.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        $declarations = [
            new SettingDeclaration(self::FRONT_ADDRESS_HEADER, SettingType::Text, self::DEFAULT_FRONT_ADDRESS_HEADER),
            new SettingDeclaration(self::SECURITY_EVENT_KEEP_DAYS, SettingType::Integer, self::DEFAULT_SECURITY_EVENT_KEEP_DAYS),
            new SettingDeclaration(self::BAD_CREDENTIAL_PER_MINUTE, SettingType::Integer, self::DEFAULT_BAD_CREDENTIAL_PER_MINUTE),
        ];
        foreach (RateLimitClass::cases() as $class) {
            $declarations[] = new SettingDeclaration(self::perSource($class), SettingType::Integer, self::defaultPerSource($class));
            if (in_array(CountedBy::Target, $class->countedBy(), true)) {
                $declarations[] = new SettingDeclaration(self::perTarget($class), SettingType::Integer, self::defaultPerTarget($class));
            }
        }

        return $declarations;
    }

    /**
     * The calls one source may make a minute until the setting is changed.
     *
     * @param  RateLimitClass  $class  The class.
     */
    private static function defaultPerSource(RateLimitClass $class): int
    {
        return match ($class) {
            RateLimitClass::PublicReading => 120,
            RateLimitClass::PublicWriting => 20,
            RateLimitClass::SignIn => 10,
            RateLimitClass::Checkout => 10,
            RateLimitClass::SignedInMember => 120,
            RateLimitClass::Admin => 300,
            RateLimitClass::Integration => 600,
            RateLimitClass::AccessCheck => 600,
            RateLimitClass::IncomingNotification => 300,
        };
    }

    /**
     * The calls aimed at one target a minute until the setting is changed.
     *
     * @param  RateLimitClass  $class  A class counted by target.
     */
    private static function defaultPerTarget(RateLimitClass $class): int
    {
        return match ($class) {
            RateLimitClass::AccessCheck => 60,
            default => 5,
        };
    }
}
