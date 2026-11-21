<?php

declare(strict_types=1);

namespace App\Services\Reports\Membership;

use App\Support\People\AgeBand;

/**
 * An age band in the words the reports of age give it (docs/design.md AGE-2, AGE-9): by the ages it holds,
 * as the bands are set when a run reads them, so a moved line renames the band with nothing in code. The
 * first band is "Under 16", a band of several ages "16 to 17", a band of one age that age alone, and the
 * last "18 and over". It decides nothing: which band a person is in is asked of the ages' one place.
 */
final class AgeBandWords
{
    /**
     * A band in words.
     *
     * @param  AgeBand  $band  The band.
     */
    public static function of(AgeBand $band): string
    {
        if ($band->until === null) {
            return $band->from === 0 ? 'Any age' : "{$band->from} and over";
        }
        if ($band->from === 0) {
            return "Under {$band->until}";
        }
        $last = $band->until - 1;

        return $last === $band->from ? (string) $band->from : "{$band->from} to {$last}";
    }
}
