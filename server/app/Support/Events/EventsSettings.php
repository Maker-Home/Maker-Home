<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The events part's setting (docs/design.md EVT-6): at how many seats left an event's seats stand as few.
 */
final readonly class EventsSettings
{
    /** At this many seats left or fewer, and more than none, an event's seats stand as few. */
    public const string FEW_SEATS = 'eventFewSeats';

    /** The default: three. */
    public const int DEFAULT_FEW_SEATS = 3;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [new SettingDeclaration(self::FEW_SEATS, SettingType::Integer, self::DEFAULT_FEW_SEATS)];
    }
}
