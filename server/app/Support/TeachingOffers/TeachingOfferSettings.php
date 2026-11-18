<?php

declare(strict_types=1);

namespace App\Support\TeachingOffers;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The teaching offers part's setting (docs/design.md EVT-18, W-51): how many days before a class with no
 * instructor starts the events role is told it still has none.
 */
final readonly class TeachingOfferSettings
{
    /** How many days before a class with no instructor starts the events role is told. */
    public const string WARNING_DAYS = 'teacherNeededWarningDays';

    /**
     * The declarations, each with the value it starts at.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [new SettingDeclaration(self::WARNING_DAYS, SettingType::Integer, 3)];
    }
}
