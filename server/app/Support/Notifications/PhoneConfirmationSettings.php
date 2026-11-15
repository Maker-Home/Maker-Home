<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of confirming a phone number by a texted code (docs/design.md SEC-14, MSG-9): how long a
 * code works, and how many codes may be asked for in an hour and in a day for one person and for one
 * number, whoever asks, and in an hour from one address. Each number is a count of codes asked for.
 *
 * With six codes a day and five wrong answers to each, a number takes at most thirty guesses a day at a
 * million codes.
 */
final readonly class PhoneConfirmationSettings
{
    /** How long a code works, in seconds. */
    public const string LIFETIME_SECONDS = 'phoneCodeLifetimeSeconds';

    /** Its default: ten minutes. */
    public const int DEFAULT_LIFETIME_SECONDS = 600;

    /** The most codes asked for one person in an hour. */
    public const string PER_PERSON_PER_HOUR = 'phoneCodesPerPersonPerHour';

    /** The most codes asked for one person in a day. */
    public const string PER_PERSON_PER_DAY = 'phoneCodesPerPersonPerDay';

    /** The most codes asked for one number in an hour, whichever record asks. */
    public const string PER_NUMBER_PER_HOUR = 'phoneCodesPerNumberPerHour';

    /** The most codes asked for one number in a day, whichever record asks. */
    public const string PER_NUMBER_PER_DAY = 'phoneCodesPerNumberPerDay';

    /** The most codes asked from one address in an hour. */
    public const string PER_ADDRESS_PER_HOUR = 'phoneCodesPerAddressPerHour';

    /** The most wrong answers a code takes; the last of them ends it. */
    public const int MOST_WRONG_ANSWERS = 5;

    /** The longest a code may be set to work, in seconds: an hour. */
    public const int MOST_LIFETIME_SECONDS = 3_600;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::LIFETIME_SECONDS, SettingType::Integer, self::DEFAULT_LIFETIME_SECONDS),
            new SettingDeclaration(self::PER_PERSON_PER_HOUR, SettingType::Integer, 3),
            new SettingDeclaration(self::PER_PERSON_PER_DAY, SettingType::Integer, 6),
            new SettingDeclaration(self::PER_NUMBER_PER_HOUR, SettingType::Integer, 3),
            new SettingDeclaration(self::PER_NUMBER_PER_DAY, SettingType::Integer, 6),
            new SettingDeclaration(self::PER_ADDRESS_PER_HOUR, SettingType::Integer, 10),
        ];
    }
}
