<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

/**
 * How much of the sample set a load makes: the whole set, which the command loads on a developer's
 * machine, or a small one, about a tenth, which the tests load.
 */
final readonly class SampleSize
{
    /**
     * @param  bool  $whole  Whether it is the whole set; the small one holds fifteen people.
     * @param  int  $weeksWalked  How many weeks before now the walk begins, and the year of money with it.
     * @param  int  $weeksBack  How many weeks before now the first sessions fall.
     * @param  int  $weeksAhead  How many weeks after now the last sessions fall.
     * @param  bool  $setsOrganization  Whether the organization's settings are set where none is stored:
     *                                  not in a test run, whose settings every test shares.
     * @param  bool  $bringsBackGrace  Whether a later load brings a member whose grace ran out back into
     *                                 grace: not in a test run, whose tests move the clock on and back
     *                                 again over one database, where a term paid on a later day would
     *                                 stand on the earlier one.
     */
    public function __construct(
        public bool $whole,
        public int $weeksWalked,
        public int $weeksBack,
        public int $weeksAhead,
        public bool $setsOrganization,
        public bool $bringsBackGrace = false,
    ) {}

    /**
     * The whole set: a year of money, walked from fifty-four weeks back, and sessions from eight weeks back
     * to twelve ahead.
     */
    public static function whole(): self
    {
        return new self(true, 54, 8, 12, true, true);
    }

    /**
     * The small set: fifteen people, eight weeks of money, and sessions from four weeks back to four ahead.
     * It leaves the organization's settings as they are, since the tests that load it share them, and
     * leaves a member whose grace ran out as they are.
     */
    public static function small(): self
    {
        return new self(false, 8, 4, 4, false);
    }
}
