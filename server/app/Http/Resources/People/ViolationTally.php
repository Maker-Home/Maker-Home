<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Enums\Violations\ViolationThreshold;
use App\Support\Violations\ViolationTally as Tally;

/**
 * A person's tally of violations now (docs/design.md VIO-3): how many of their violations count, their points,
 * and the threshold they reach. Worked out at each read, never stored.
 */
final readonly class ViolationTally
{
    /**
     * @param  int  $counting  How many of their violations count now.
     * @param  int  $points  The sum of the points of those.
     * @param  ViolationThreshold  $thresholdReached  The threshold the points reach under the settings as they stand now.
     */
    public function __construct(
        public int $counting,
        public int $points,
        public ViolationThreshold $thresholdReached,
    ) {}

    /**
     * The answer for a tally; null for none worked out.
     *
     * @param  ?Tally  $tally  The tally.
     */
    public static function of(?Tally $tally): ?self
    {
        return $tally === null ? null : new self($tally->counting, $tally->points, $tally->threshold());
    }
}
