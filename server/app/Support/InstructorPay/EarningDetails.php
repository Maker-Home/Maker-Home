<?php

declare(strict_types=1);

namespace App\Support\InstructorPay;

/**
 * What one instructor's figure for a class was worked out from (docs/design.md INS-4), enough for a person
 * to check it: the terms the class kept, how many meetings it had, the seconds its meetings were scheduled
 * for, the seconds this instructor taught, the people who came, the fees the class collected before tax
 * and after refunds, and this instructor's percent of what the class earned as a whole.
 */
final readonly class EarningDetails
{
    /**
     * @param  PayTerms  $terms  The terms the class kept: never none, nor none set.
     * @param  int  $meetings  How many meetings the class had.
     * @param  int  $scheduledSeconds  The meetings' lengths, added up.
     * @param  int  $taughtSeconds  What this instructor taught, from the times recorded or else the scheduled ones.
     * @param  int  $headCount  The people checked in at one meeting or more, each once, with the guests who came with them.
     * @param  int  $feesCollected  What the class's seats were paid, less what was given back, before tax, in minor units; the materials fees too where the terms count them.
     * @param  int  $percent  This instructor's whole percent of what the class earned as a whole.
     */
    public function __construct(
        public PayTerms $terms,
        public int $meetings,
        public int $scheduledSeconds,
        public int $taughtSeconds,
        public int $headCount,
        public int $feesCollected,
        public int $percent,
    ) {}
}
