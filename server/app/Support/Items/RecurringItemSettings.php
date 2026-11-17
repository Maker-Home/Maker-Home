<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the holdings of extra items (docs/design.md SVC-6): how many days before a holding
 * that will not renew expires its holder is told.
 */
final readonly class RecurringItemSettings
{
    /**
     * The days before its last paid day that the holder of a holding that will not renew is told it will
     * expire: one whose ending was asked for, or whose holder's membership has lapsed or ended.
     */
    public const string EXPIRING_NOTICE_DAYS = 'itemExpiringNoticeDays';

    /** The default days before. */
    public const int DEFAULT_EXPIRING_NOTICE_DAYS = 14;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::EXPIRING_NOTICE_DAYS, SettingType::Integer, self::DEFAULT_EXPIRING_NOTICE_DAYS),
        ];
    }
}
