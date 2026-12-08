<?php

declare(strict_types=1);

namespace App\Support\Violations;

use App\Enums\Violations\ViolationThreshold;

/**
 * A person's tally of violations now (docs/design.md VIO-3): how many of their violations count, the sum of
 * their points, the thresholds as set now and the threshold reached. Worked out when asked, never stored (P6).
 */
final readonly class ViolationTally
{
    /**
     * @param  int  $counting  How many of their violations count now.
     * @param  int  $points  The sum of the points of those.
     * @param  int  $suspendAt  The suspension threshold, as set now.
     * @param  int  $endAt  The ending threshold, as set now.
     */
    public function __construct(
        public int $counting,
        public int $points,
        public int $suspendAt,
        public int $endAt,
    ) {}

    /**
     * The threshold the points reach: the ending one where they reach it, then the suspension one.
     */
    public function threshold(): ViolationThreshold
    {
        return self::reached($this->points, $this->suspendAt, $this->endAt);
    }

    /**
     * The threshold some points reach under two thresholds. The one home of the rule.
     *
     * @param  int  $points  The points.
     * @param  int  $suspendAt  The suspension threshold.
     * @param  int  $endAt  The ending threshold.
     */
    public static function reached(int $points, int $suspendAt, int $endAt): ViolationThreshold
    {
        if ($points >= $endAt) {
            return ViolationThreshold::End;
        }

        return $points >= $suspendAt ? ViolationThreshold::Suspend : ViolationThreshold::None;
    }
}
