<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Enums\EventGround\AgeLine;
use App\Support\People\AgeBand;

/**
 * What an event's age lines say to a person, short enough to stand alone as a mark on a line of the
 * calendar (docs/design.md AGE-4, EVT-12): the youngest bands shut out read as the age from which a person
 * may come ("Ages 16 and up"), a band that comes with a guardian says so ("Ages 16 and 17 come with a
 * guardian", "Under 18 come with a guardian"), and a band shut out above an open one says it is not for
 * them ("Not for ages 65 and up"). A band that comes alone says nothing.
 */
final class AgeWords
{
    /**
     * The words of every band's line, youngest first.
     *
     * @param  list<array{band: AgeBand, line: AgeLine}>  $bands  Every band with its line, youngest first.
     * @return list<string> Each a mark with no full stop; none where every band comes alone.
     */
    public static function of(array $bands): array
    {
        $shut = 0;
        while ($shut < count($bands) && $bands[$shut]['line'] === AgeLine::NotAtAll) {
            $shut++;
        }
        if ($shut === count($bands) && $shut > 0) {
            return ['Not open to any age'];
        }
        $words = $shut > 0 ? ['Ages '.$bands[$shut]['band']->from.' and up'] : [];
        foreach (array_slice($bands, $shut) as $band) {
            $words = match ($band['line']) {
                AgeLine::WithGuardian => [...$words, self::guardian($band['band'])],
                AgeLine::NotAtAll => [...$words, 'Not for '.lcfirst(self::ages($band['band']))],
                AgeLine::Alone => $words,
            };
        }

        return $words;
    }

    /**
     * A band that comes with a guardian, in words.
     *
     * @param  AgeBand  $band  The band.
     */
    private static function guardian(AgeBand $band): string
    {
        if ($band->from === 0 && $band->until === null) {
            return 'Everyone attends with a guardian';
        }
        $ages = self::ages($band);

        return $ages.(str_starts_with($ages, 'Age ') ? ' comes' : ' come').' with a guardian';
    }

    /**
     * The ages of a band, as the start of a sentence: "Under 13", "Age 16", "Ages 16 and 17",
     * "Ages 13 to 17", "Ages 18 and up".
     *
     * @param  AgeBand  $band  The band.
     */
    private static function ages(AgeBand $band): string
    {
        return match (true) {
            $band->until === null => "Ages {$band->from} and up",
            $band->from === 0 => "Under {$band->until}",
            $band->until - 1 === $band->from => "Age {$band->from}",
            $band->until - 2 === $band->from => "Ages {$band->from} and ".($band->until - 1),
            default => "Ages {$band->from} to ".($band->until - 1),
        };
    }
}
