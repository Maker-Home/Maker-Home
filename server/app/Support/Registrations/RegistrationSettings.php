<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The registrations part's settings (docs/design.md AGR-4, EVT-12, EVT-6, SEC-13): which agreement is the
 * waiver an event asks, by the key an admin gave it. Until one is named, an event that asks the waiver
 * takes no registration, since nobody could be shown to have signed it. How long a seat is held while
 * its purchase is paid, and how many free seats at one event one caller's address is given in a day.
 */
final readonly class RegistrationSettings
{
    /** The key of the agreement that is the waiver an event asks; empty for none named yet. */
    public const string WAIVER_AGREEMENT = 'eventWaiverAgreement';

    /** How many seconds a seat is held while its purchase is paid (EVT-6). */
    public const string SEAT_HOLD_SECONDS = 'eventSeatHoldSeconds';

    /** How many free seats at one event one caller's address is given in a day (SEC-13). */
    public const string FREE_SEATS_PER_ADDRESS = 'freeSeatsPerAddress';

    /** The default seconds a seat is held: ten minutes. */
    public const int DEFAULT_SEAT_HOLD_SECONDS = 600;

    /** The default free seats at one event for one address in a day. */
    public const int DEFAULT_FREE_SEATS_PER_ADDRESS = 4;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::WAIVER_AGREEMENT, SettingType::Text, ''),
            new SettingDeclaration(self::SEAT_HOLD_SECONDS, SettingType::Integer, self::DEFAULT_SEAT_HOLD_SECONDS),
            new SettingDeclaration(self::FREE_SEATS_PER_ADDRESS, SettingType::Integer, self::DEFAULT_FREE_SEATS_PER_ADDRESS),
        ];
    }
}
