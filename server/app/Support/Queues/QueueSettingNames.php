<?php

declare(strict_types=1);

namespace App\Support\Queues;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The queues part's settings (docs/design.md LOG-5, R40): how long a logged error, or a plugin's
 * fault, stays in the system faults queue, since neither has a fact that changes afterwards and each
 * leaves by age, until a person resolves it; and how many posts one run of the posting of each new item
 * hands one place (QUE-4).
 */
final class QueueSettingNames
{
    /** The setting: the hours a logged error or a plugin fault stays in the system faults queue. */
    public const string FAULT_HOURS = 'queuesSystemFaultHours';

    /** Its default: three days, so a fault logged before a weekend is still there after it. */
    public const int DEFAULT_FAULT_HOURS = 72;

    /**
     * The setting: the most posts one run of each new item's posting hands one place. Past it the run
     * posts one line saying how many more items came, and those are not posted one by one.
     */
    public const string POSTS_PER_RUN = 'queuePostsPerRunPerPlace';

    /** Its default: ten, the alert's own most in a minute (R217), since the run is once a minute. */
    public const int DEFAULT_POSTS_PER_RUN = 10;

    /**
     * The settings the part declares.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::FAULT_HOURS, SettingType::Integer, self::DEFAULT_FAULT_HOURS),
            new SettingDeclaration(self::POSTS_PER_RUN, SettingType::Integer, self::DEFAULT_POSTS_PER_RUN),
        ];
    }
}
