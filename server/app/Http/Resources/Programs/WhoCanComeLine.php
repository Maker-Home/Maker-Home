<?php

declare(strict_types=1);

namespace App\Http\Resources\Programs;

use App\Enums\Sessions\AgeLine;
use App\Support\Contract\Example;
use App\Support\People\AgeBand;

/**
 * The line for one age band in who can come, as the API gives it (AGE-2, AGE-4): the
 * band as the bands are set now, from the age it starts at up to, but not including, the age it ends at,
 * and what a person of it may do. A band with no line of its own reads alone.
 */
#[Example(['fromAge' => 16, 'untilAge' => 18, 'line' => 'withGuardian'])]
final readonly class WhoCanComeLine
{
    /**
     * @param  int  $fromAge  The age the band starts at, in whole years: the band's name.
     * @param  ?int  $untilAge  The first age past the band; null for the last band, which has no upper end.
     * @param  AgeLine  $line  What a person of the band may do.
     */
    public function __construct(
        public int $fromAge,
        public ?int $untilAge,
        public AgeLine $line,
    ) {}

    /**
     * The answer for one band's line.
     *
     * @param  AgeBand  $band  The band.
     * @param  AgeLine  $line  Its line.
     */
    public static function of(AgeBand $band, AgeLine $line): self
    {
        return new self($band->from, $band->until, $line);
    }
}
