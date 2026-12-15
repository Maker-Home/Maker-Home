<?php

declare(strict_types=1);

namespace App\Support\Demand;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The class demand part's settings (docs/design.md EVT-18, EVT-20, REP-10): how many people wanting a
 * program with no class coming make it need a teacher, how many of a program's last classes are looked at
 * to say whether it has unmet demand, and how many of those must have begun with a place still on the
 * waiting list for it not to be; and whether the holders due for renewal or expired in a certification
 * a program refreshes count among the people who want it (CERT-8), which starts off.
 */
final readonly class DemandSettings
{
    /** How many people wanting a program with no class coming make it need a teacher. */
    public const string THRESHOLD = 'demandThreshold';

    /** Whether the holders due for renewal or expired in a certification a program refreshes count among the people who want it. */
    public const string COUNTS_EXPIRING = 'demandCountsExpiring';

    /** How many of a program's last classes that have started are looked at. */
    public const string CLASSES = 'unmetDemandSessions';

    /** How many of those must have begun with a place still on the waiting list for the program to have unmet demand. */
    public const string CLASSES_WAITING = 'unmetDemandSessionsWaiting';

    /**
     * The declarations, each with the value it starts at.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::THRESHOLD, SettingType::Integer, 3),
            new SettingDeclaration(self::CLASSES, SettingType::Integer, 4),
            new SettingDeclaration(self::CLASSES_WAITING, SettingType::Integer, 2),
            new SettingDeclaration(self::COUNTS_EXPIRING, SettingType::Boolean, false),
        ];
    }
}
