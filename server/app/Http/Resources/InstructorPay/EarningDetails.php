<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Http\Resources\Memberships\Money;
use App\Support\InstructorPay\EarningDetails as DetailsValue;

/**
 * What a line of earnings was worked out from, as the API gives it (docs/design.md INS-4), enough for a
 * person to check the figure.
 */
final readonly class EarningDetails
{
    /**
     * @param  PayArrangement  $terms  The terms the class kept when its attendance was submitted, which were applied.
     * @param  int  $meetings  How many meetings the class had.
     * @param  int  $scheduledSeconds  The meetings' scheduled lengths, added up.
     * @param  int  $taughtSeconds  What this instructor taught: at each meeting the stop recorded or else the scheduled end, less the start recorded or else the scheduled start.
     * @param  int  $headCount  The people checked in at one meeting or more, each once, with the guests who came with them.
     * @param  Money  $feesCollected  What the class's seats were paid, less what was given back, before tax; with the materials fees where the terms count them.
     * @param  int  $percent  This instructor's whole percent of what the class earned as a whole. Pay by the hour is not divided.
     */
    public function __construct(
        public PayArrangement $terms,
        public int $meetings,
        public int $scheduledSeconds,
        public int $taughtSeconds,
        public int $headCount,
        public Money $feesCollected,
        public int $percent,
    ) {}

    /**
     * The answer for the facts of a line.
     *
     * @param  DetailsValue  $details  The details.
     * @param  string  $currency  The line's currency.
     */
    public static function of(DetailsValue $details, string $currency): self
    {
        return new self(PayArrangement::of($details->terms), $details->meetings, $details->scheduledSeconds, $details->taughtSeconds, $details->headCount, new Money($details->feesCollected, $currency), $details->percent);
    }
}
