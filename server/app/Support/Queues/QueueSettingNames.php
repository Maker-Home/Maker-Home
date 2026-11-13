<?php

declare(strict_types=1);

namespace App\Support\Queues;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The queues part's settings (docs/design.md LOG-5, R40): how long a logged error, or a provider's
 * fault, stays in the system faults queue. Neither has a fact that changes afterwards, so each leaves by
 * age.
 */
final class QueueSettingNames
{
    /** The setting: the hours a logged error or a provider fault stays in the system faults queue. */
    public const string FAULT_HOURS = 'queuesSystemFaultHours';

    /** Its default: three days, so a fault logged before a weekend is still there after it. */
    public const int DEFAULT_FAULT_HOURS = 72;

    /**
     * The settings the part declares.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [new SettingDeclaration(self::FAULT_HOURS, SettingType::Integer, self::DEFAULT_FAULT_HOURS)];
    }
}
