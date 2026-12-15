<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\AgeLine;
use App\ApiClient\ProgramAudience;
use App\ApiClient\TimeOfDay;
use App\ApiClient\Weekday;
use App\ApiClient\WhoCanCome;
use App\ApiClient\WhoCanComeLine;

/**
 * The words of the member's pages of classes (docs/design.md EVT-17): the days and the times of day that
 * suit a person, as their boxes and as the one short line a request is shown with, and who can come to a
 * program, in the words the calendar uses for a session. Every value is the server's; this writes the
 * words for each and decides nothing.
 *
 * Who can come: "For members" for a program for members, then its age lines as the calendar's marks say
 * them: the youngest bands shut out as the age from which a person may come ("Ages 16 and up"), a band
 * that comes with a guardian ("Ages 13 to 17 come with a guardian"), and a band shut out above an open
 * one ("Not for ages 65 and up"). A band that comes alone says nothing, so a program for everyone that
 * every age comes to alone has no words.
 */
final class SessionRequestWords
{
    /** The days of the week, in the order the boxes stand, by the value the server takes. */
    public const array WEEKDAYS = [
        'monday' => 'Monday',
        'tuesday' => 'Tuesday',
        'wednesday' => 'Wednesday',
        'thursday' => 'Thursday',
        'friday' => 'Friday',
        'saturday' => 'Saturday',
        'sunday' => 'Sunday',
    ];

    /** The times of day, in the order the boxes stand, by the value the server takes. */
    public const array TIMES = [
        'morning' => 'Morning',
        'afternoon' => 'Afternoon',
        'evening' => 'Evening',
    ];

    /** The line's part for no day chosen, which means any. */
    public const string ANY_DAY = 'Any day';

    /** The line's part for no time chosen, which means any. */
    public const string ANY_TIME = 'Any time';

    /** What a program for members says first. */
    public const string FOR_MEMBERS = 'For members';

    /**
     * The days and the times of a request as one short line: "Monday, Saturday · Evening", in the order
     * of the week and of the day, with "Any day" or "Any time" for a list left empty.
     *
     * @param  list<Weekday|string>  $weekdays  The days that suit, as the server answers them.
     * @param  list<TimeOfDay|string>  $timesOfDay  The times that suit, as the server answers them.
     */
    public static function when(array $weekdays, array $timesOfDay): string
    {
        $days = self::chosen(self::WEEKDAYS, $weekdays);
        $times = self::chosen(self::TIMES, $timesOfDay);

        return ($days === [] ? self::ANY_DAY : implode(', ', $days)).' · '.($times === [] ? self::ANY_TIME : implode(', ', $times));
    }

    /**
     * Who can come to a program, each a line or a mark with no full stop.
     *
     * @param  WhoCanCome  $group  Who can come, as the server answers it.
     * @return list<string> None where there is nothing to say.
     */
    public static function whoCanCome(WhoCanCome $group): array
    {
        $words = $group->audience === ProgramAudience::Members ? [self::FOR_MEMBERS] : [];
        $bands = $group->ageLines;
        usort($bands, static fn (WhoCanComeLine $one, WhoCanComeLine $other): int => $one->fromAge <=> $other->fromAge);
        $shut = 0;
        while ($shut < count($bands) && $bands[$shut]->line === AgeLine::NotAtAll) {
            $shut++;
        }
        if ($shut > 0 && $shut === count($bands)) {
            return [...$words, 'Not open to any age'];
        }
        if ($shut > 0) {
            $words[] = 'Ages '.$bands[$shut]->fromAge.' and up';
        }
        foreach (array_slice($bands, $shut) as $band) {
            if ($band->line === AgeLine::WithGuardian) {
                $words[] = self::guardian($band);
            } elseif ($band->line === AgeLine::NotAtAll) {
                $words[] = 'Not for '.lcfirst(self::ages($band));
            }
        }

        return $words;
    }

    /**
     * The words of the values chosen, in the order of the list of all of them; a value the list does not
     * hold is left out.
     *
     * @param  array<string, string>  $all  Every value with its words, in order.
     * @param  list<\BackedEnum|string>  $values  The values chosen.
     * @return list<string>
     */
    private static function chosen(array $all, array $values): array
    {
        $given = array_map(static fn (\BackedEnum|string $value): string => $value instanceof \BackedEnum ? (string) $value->value : $value, $values);

        return array_values(array_filter($all, static fn (string $value): bool => in_array($value, $given, true), ARRAY_FILTER_USE_KEY));
    }

    /**
     * A band that comes with a guardian, in words.
     *
     * @param  WhoCanComeLine  $band  The band.
     */
    private static function guardian(WhoCanComeLine $band): string
    {
        if ($band->fromAge === 0 && $band->untilAge === null) {
            return 'Everyone attends with a guardian';
        }
        $ages = self::ages($band);

        return $ages.(str_starts_with($ages, 'Age ') ? ' comes' : ' come').' with a guardian';
    }

    /**
     * The ages of a band, as the start of a sentence: "Under 13", "Age 16", "Ages 16 and 17",
     * "Ages 13 to 17", "Ages 18 and up".
     *
     * @param  WhoCanComeLine  $band  The band.
     */
    private static function ages(WhoCanComeLine $band): string
    {
        $from = $band->fromAge;
        $until = $band->untilAge;

        return match (true) {
            $until === null => "Ages {$from} and up",
            $from === 0 => "Under {$until}",
            $until - 1 === $from => "Age {$from}",
            $until - 2 === $from => "Ages {$from} and ".($until - 1),
            default => "Ages {$from} to ".($until - 1),
        };
    }
}
