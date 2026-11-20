<?php

declare(strict_types=1);

namespace App\Support\RateLimits;

use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\SettingType;
use App\Support\SettingDeclaration;
use App\Support\Settings\SettingChecks;

/**
 * The settings of the rate limits part, by name, with their defaults (docs/design.md SEC-7, SEC-28,
 * SEC-54). The numbers of every limit are settings, never code: one setting a class for its sources, one
 * for the failures of its sources in a minute, and one more for a class that is also counted by target.
 * Each counts calls in its class's window, a minute but for a class that counts them a day. So are the numbers at
 * which a security event reaches a person: one setting a type, the count in one window, and how long it
 * stays in its queue.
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

    /**
     * The header the front states the scheme a browser reached it by in, read only on the connector's
     * listener (SEC-18): a request it does not state came over HTTPS is sent to the https address.
     */
    public const string FRONT_SCHEME_HEADER = 'frontSchemeHeader';

    /**
     * The front's scheme header until the setting is changed: the one most fronts state the scheme in. Unlike
     * the address, a scheme a caller forges through a front that passes the header on unchanged deceives
     * nobody but that caller, about their own request; a front that states nothing has every request sent
     * to the https address, which it states nothing about either, so the mistake is a loop a person sees
     * and never a page served over plain HTTP.
     */
    public const string DEFAULT_FRONT_SCHEME_HEADER = 'X-Forwarded-Proto';

    /** The longest name a header of the front is given. */
    private const int HEADER_NAME_MAX_LENGTH = 100;

    /** How many refused credentials one address may send a minute (SEC-7, SEC-28). */
    public const string BAD_CREDENTIAL_PER_MINUTE = 'rateLimitBadCredentialPerMinute';

    /** The refused credentials one address may send a minute until the setting is changed. */
    public const int DEFAULT_BAD_CREDENTIAL_PER_MINUTE = 10;

    /**
     * How many messages a minute may be sent to one address a member typed, whatever the class of the call
     * that sends them (SEC-14): a target of its own, so a signed-in member's or an admin's allowance for
     * one target never loosens the brake on mail to an address that may be anyone's. Only
     * {@see RateLimitTarget::typedAddress()} names it, and the count is one for every class.
     */
    public const string TYPED_ADDRESS_PER_TARGET = 'rateLimitTypedAddressPerTargetPerMinute';

    /** The messages to one typed address a minute until the setting is changed: the public figure. */
    public const int DEFAULT_TYPED_ADDRESS_PER_TARGET = 5;

    /** How many days a security event is kept after it was last counted. */
    public const string SECURITY_EVENT_KEEP_DAYS = 'securityEventKeepDays';

    /** The days a security event is kept until the setting is changed. */
    public const int DEFAULT_SECURITY_EVENT_KEEP_DAYS = 90;

    /** How many hours a security event past its number stays in the security events queue (SEC-28). */
    public const string SECURITY_ALERT_HOURS = 'securityAlertHours';

    /** The hours it stays until the setting is changed: long enough to be seen after a weekend. */
    public const int DEFAULT_SECURITY_ALERT_HOURS = 72;

    /**
     * The name of a type's setting for the count of one window at which it reaches the security events
     * queue (SEC-28).
     *
     * @param  SecurityEventType  $type  The type.
     */
    public static function alertAt(SecurityEventType $type): string
    {
        return 'securityAlertAt'.ucfirst($type->value);
    }

    /**
     * The count at which a type reaches the queue until its setting is changed: a key calling from a new
     * address or far above its own recent days at once, since each alerts and the second is counted once a
     * key a day; a frontend's key past one of its own numbers at once, since each number is set well above
     * honest use; a first-party frontend's key that outlived its maker at once, since it is counted once;
     * a caller's scans of codes that belong to nobody reaching a cap, and a source reaching a failure
     * limit, at once, since each is counted once a window; a hardware's key from outside the building's network at once, since the hardware does not
     * work from there; the rest when a window holds more than a mistake would make.
     *
     * @param  SecurityEventType  $type  The type.
     */
    public static function defaultAlertAt(SecurityEventType $type): int
    {
        return match ($type) {
            SecurityEventType::KeyNewAddress, SecurityEventType::KeyUnusualVolume, SecurityEventType::KeyOutsideBuilding => 1,
            SecurityEventType::PermissionRefused => 10,
            SecurityEventType::OverLimit, SecurityEventType::BadCredential, SecurityEventType::WrongPassword, SecurityEventType::WrongPasswordForAddress => 20,
            SecurityEventType::AddressBlocked => 100,
            SecurityEventType::KeyPasswordChecksOverLimit, SecurityEventType::KeyLinkRequestsOverLimit, SecurityEventType::KeyBrowsersOverLimit => 1,
            SecurityEventType::MarkedKeyOutlivesMaker => 1,
            SecurityEventType::UnknownCodesCapReached => 1,
            SecurityEventType::FailureLimitReached => 1,
        };
    }

    /**
     * The check of the front's scheme header: a header's name, never empty, since without one no request
     * on the connector's listener could be told to have come over HTTPS.
     *
     * @return \Closure(string|int|bool|array<array-key, mixed>): ?string
     */
    public static function frontSchemeHeaderCheck(): \Closure
    {
        return static fn (string|int|bool|array $value): ?string => is_string($value) && strlen($value) <= self::HEADER_NAME_MAX_LENGTH && preg_match('/^[A-Za-z0-9-]+\z/', $value) === 1
            ? null : 'This is the name of the header the front states the scheme in, such as '.self::DEFAULT_FRONT_SCHEME_HEADER.': letters, digits and dashes, at most '.self::HEADER_NAME_MAX_LENGTH.'.';
    }

    /** The highest count of one window a type may be set to reach the queue at: higher would silence it. */
    public const int MOST_ALERT_AT = 1000;

    /**
     * The check of a type's setting for the count at which it reaches the queue: exactly 1 for a key's
     * types, for a first-party frontend's key that outlived its maker, for reaching a cap on scanned
     * codes that belong to nobody and for reaching a failure limit, each counted once for what it marks, so any other number would end that
     * alert; from 1 to {@see MOST_ALERT_AT} for the rest, which no window of a working limit fails to reach
     * when it is being abused.
     *
     * @param  SecurityEventType  $type  The type.
     * @return \Closure(string|int|bool|array<array-key, mixed>): ?string
     */
    public static function alertAtCheck(SecurityEventType $type): \Closure
    {
        if (in_array($type, [SecurityEventType::KeyNewAddress, SecurityEventType::KeyUnusualVolume], true)) {
            return static fn (string|int|bool|array $value): ?string => $value === 1 ? null : 'A key\'s new address and its unusual volume are each counted once, so each alerts at 1 and at nothing else.';
        }
        if ($type === SecurityEventType::MarkedKeyOutlivesMaker) {
            return static fn (string|int|bool|array $value): ?string => $value === 1 ? null : 'A first-party frontend\'s key that outlived its maker is counted once, so it alerts at 1 and at nothing else.';
        }
        if ($type === SecurityEventType::UnknownCodesCapReached) {
            return static fn (string|int|bool|array $value): ?string => $value === 1 ? null : 'Reaching a cap on scanned codes that belong to nobody is counted once, so it alerts at 1 and at nothing else.';
        }
        if ($type === SecurityEventType::FailureLimitReached) {
            return static fn (string|int|bool|array $value): ?string => $value === 1 ? null : 'Reaching a failure limit is counted once a minute, so it alerts at 1 and at nothing else.';
        }

        return static fn (string|int|bool|array $value): ?string => is_int($value) && $value >= 1 && $value <= self::MOST_ALERT_AT
            ? null : 'This setting is a whole number from 1 to '.self::MOST_ALERT_AT.'.';
    }

    /**
     * The name of a class's setting for one source in its window: a minute, an hour for a class that
     * counts an hour, or a day for a class that counts a day.
     *
     * @param  RateLimitClass  $class  The class.
     */
    public static function perSource(RateLimitClass $class): string
    {
        return 'rateLimit'.ucfirst($class->value).match ($class->windowSeconds()) {
            86_400 => 'PerDay',
            3_600 => 'PerHour',
            default => 'PerMinute',
        };
    }

    /**
     * The name of a class's setting for the scanned codes that belong to nobody one caller may send in an
     * hour, for a class that caps them (ACC-25).
     *
     * @param  RateLimitClass  $class  A class that caps codes that belong to nobody.
     */
    public static function unknownCodesPerHour(RateLimitClass $class): string
    {
        return 'rateLimit'.ucfirst($class->value).'UnknownCodesPerHour';
    }

    /**
     * The name of a class's setting for the scanned codes that belong to nobody one caller may send in a
     * day, for a class that caps them (ACC-25).
     *
     * @param  RateLimitClass  $class  A class that caps codes that belong to nobody.
     */
    public static function unknownCodesPerDay(RateLimitClass $class): string
    {
        return 'rateLimit'.ucfirst($class->value).'UnknownCodesPerDay';
    }

    /**
     * The codes that belong to nobody one caller may scan in an hour until the setting is changed: more
     * than a class's mistaken scans, and a few hundred guesses a day at most (ACC-25).
     */
    public const int DEFAULT_UNKNOWN_CODES_PER_HOUR = 30;

    /** The codes that belong to nobody one caller may scan in a day until the setting is changed. */
    public const int DEFAULT_UNKNOWN_CODES_PER_DAY = 100;

    /** The most failures a minute a class's setting may allow one source. */
    public const int MOST_FAILURES_PER_MINUTE = 1000;

    /**
     * The name of a class's setting for the failures one source may make in a minute, whatever the
     * window of the class's calls (SEC-7): past it, every call of the class from that source is refused
     * until the minute ends.
     *
     * @param  RateLimitClass  $class  The class.
     */
    public static function failuresPerMinute(RateLimitClass $class): string
    {
        return 'rateLimit'.ucfirst($class->value).'FailuresPerMinute';
    }

    /**
     * The check of a class's failure setting: a whole number from 1 to {@see MOST_FAILURES_PER_MINUTE}.
     *
     * @return \Closure(string|int|bool|array<array-key, mixed>): ?string
     */
    public static function failuresPerMinuteCheck(): \Closure
    {
        return SettingChecks::between(1, self::MOST_FAILURES_PER_MINUTE);
    }

    /**
     * The failures one source may make in a minute until the setting is changed: well below the class's
     * calls, and above what an honest caller makes: a mistyped code or a form sent back a few times, a
     * fumbled card at a door, a sync meeting records gone. A class counted by address is set for the
     * organization's own building, where everyone shares one address and a group of new members signs in
     * at once; each account keeps its own waits, which are what hold a guesser of one password. A code
     * handed in to set up hardware is held lowest.
     *
     * @param  RateLimitClass  $class  The class.
     */
    public static function defaultFailuresPerMinute(RateLimitClass $class): int
    {
        return match ($class) {
            RateLimitClass::PublicReading => 30,
            RateLimitClass::PublicWriting => 20,
            RateLimitClass::SignIn => 20,
            RateLimitClass::SignInStep => 20,
            RateLimitClass::Checkout => 10,
            RateLimitClass::SignedInMember => 20,
            RateLimitClass::Admin => 30,
            RateLimitClass::Integration => 60,
            RateLimitClass::AccessCheck => 20,
            RateLimitClass::IncomingNotification => 10,
            RateLimitClass::HardwareSetUp => 3,
            RateLimitClass::ClassScheduling => 10,
            // One tablet's key is shared by everyone at a class's door, and each person who arrives before
            // check-in opens is refused: a number that a line of early arrivals does not reach.
            RateLimitClass::CheckIn => 40,
            RateLimitClass::EventWalkInCode => 5,
        };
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
            new SettingDeclaration(self::FRONT_SCHEME_HEADER, SettingType::Text, self::DEFAULT_FRONT_SCHEME_HEADER),
            new SettingDeclaration(self::SECURITY_EVENT_KEEP_DAYS, SettingType::Integer, self::DEFAULT_SECURITY_EVENT_KEEP_DAYS),
            new SettingDeclaration(self::BAD_CREDENTIAL_PER_MINUTE, SettingType::Integer, self::DEFAULT_BAD_CREDENTIAL_PER_MINUTE),
            new SettingDeclaration(self::SECURITY_ALERT_HOURS, SettingType::Integer, self::DEFAULT_SECURITY_ALERT_HOURS),
            new SettingDeclaration(self::TYPED_ADDRESS_PER_TARGET, SettingType::Integer, self::DEFAULT_TYPED_ADDRESS_PER_TARGET),
        ];
        foreach (SecurityEventType::cases() as $type) {
            $declarations[] = new SettingDeclaration(self::alertAt($type), SettingType::Integer, self::defaultAlertAt($type));
        }
        foreach (RateLimitClass::cases() as $class) {
            $declarations[] = new SettingDeclaration(self::perSource($class), SettingType::Integer, self::defaultPerSource($class));
            $declarations[] = new SettingDeclaration(self::failuresPerMinute($class), SettingType::Integer, self::defaultFailuresPerMinute($class));
            if (in_array(CountedBy::Target, $class->countedBy(), true)) {
                $declarations[] = new SettingDeclaration(self::perTarget($class), SettingType::Integer, self::defaultPerTarget($class));
            }
            if ($class->capsUnknownCodes()) {
                $declarations[] = new SettingDeclaration(self::unknownCodesPerHour($class), SettingType::Integer, self::DEFAULT_UNKNOWN_CODES_PER_HOUR);
                $declarations[] = new SettingDeclaration(self::unknownCodesPerDay($class), SettingType::Integer, self::DEFAULT_UNKNOWN_CODES_PER_DAY);
            }
        }

        return $declarations;
    }

    /**
     * The calls one source may make in its class's window until the setting is changed: ten classes a
     * day for an instructor's scheduling, and twenty event walk-in codes an hour for an instructor at the
     * door. The steps of signing in that check nothing are allowed several a sign-in, for the pages a
     * person draws on the way, and for several people behind one address.
     *
     * @param  RateLimitClass  $class  The class.
     */
    private static function defaultPerSource(RateLimitClass $class): int
    {
        return match ($class) {
            RateLimitClass::PublicReading => 120,
            RateLimitClass::PublicWriting => 20,
            RateLimitClass::SignIn => 10,
            RateLimitClass::SignInStep => 60,
            RateLimitClass::Checkout => 10,
            RateLimitClass::SignedInMember => 120,
            RateLimitClass::Admin => 300,
            RateLimitClass::Integration => 600,
            RateLimitClass::AccessCheck => 600,
            RateLimitClass::IncomingNotification => 300,
            RateLimitClass::HardwareSetUp => 10,
            RateLimitClass::ClassScheduling => 10,
            RateLimitClass::CheckIn => 120,
            RateLimitClass::EventWalkInCode => 20,
        };
    }

    /**
     * The calls aimed at one target a minute until the setting is changed: for a signed-in member's calls
     * about one target and for an admin's, these are starting values, each a setting an admin may change.
     *
     * @param  RateLimitClass  $class  A class counted by target.
     */
    private static function defaultPerTarget(RateLimitClass $class): int
    {
        return match ($class) {
            RateLimitClass::AccessCheck => 60,
            RateLimitClass::SignedInMember => 20,
            RateLimitClass::Admin => 60,
            default => 5,
        };
    }
}
