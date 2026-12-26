<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;
use App\Support\InstructorPay\EarningDetails as DetailsValue;

/**
 * What a line of earnings was worked out from, as the API gives it (INS-4), enough for a
 * person to check the figure.
 */
#[Example(['scheduledSeconds' => 10800, 'taughtSeconds' => 10800, 'headCount' => 8, 'percent' => 100])]
final readonly class EarningDetails
{
    /**
     * @param  PayArrangement  $terms  The terms the session kept when its attendance was submitted, which were applied.
     * @param  int  $scheduledSeconds  The session's scheduled length: its end less its start.
     * @param  int  $taughtSeconds  What this instructor taught: the stop recorded or else the scheduled end, less the start recorded or else the scheduled start.
     * @param  int  $headCount  The people checked in, each once, with the guests who came with them.
     * @param  Money  $feesCollected  What the session's seats were paid, less what was given back, before tax; with the materials fees where the terms count them.
     * @param  int  $percent  This instructor's whole percent of what the session earned as a whole. Pay by the hour is not divided.
     */
    public function __construct(
        public PayArrangement $terms,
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
        return new self(PayArrangement::of($details->terms), $details->scheduledSeconds, $details->taughtSeconds, $details->headCount, new Money($details->feesCollected, $currency), $details->percent);
    }
}
