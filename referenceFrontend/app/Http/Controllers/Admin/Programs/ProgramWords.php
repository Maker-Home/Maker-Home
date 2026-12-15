<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Programs;

use App\ApiClient\AgeLine;
use App\ApiClient\Money;
use App\ApiClient\PricingLevel;
use App\Support\Admin\MoneyAmount;
use App\Support\Admin\Sessions\PricingLevelForm;
use App\Support\Admin\Words;

/**
 * A program's facts as its screens say them (docs/design.md EVT-1, EVT-5, AGE-4). A price or a duration
 * the program does not set reads "Not set", which is never the same as zero: a price of zero reads "Free".
 * A materials fee not set, or of zero, reads "None", and seats not set on the program or a level "No limit". A list shows one price
 * across a record's pricing levels, as "From" the least where it offers several (EVT-43). An age band is said from the ages readProgram answers for it, and its line
 * as a plain answer to whether a person of that band may attend; a line a newer server sends that this
 * frontend does not know reads as its own words. The list of programs writes the day a class starts, and
 * draws a count of instructors of one or none in the warning tone (CERT-11).
 */
final class ProgramWords
{
    /** Why a class's own controls stand disabled on an Event program: the words of the refusal `notAClass` (EVT-1). */
    public const string NOT_A_CLASS = 'This program is an event, so it has no instructors, pay arrangement, certifications or reviews.';

    /** How the list of programs writes the day a class starts. */
    private const string DAY_SHOWN = 'j M Y';

    /** What a price or a duration the program does not set reads. */
    public const string NOT_SET = 'Not set';

    /** The three answers for one band, in the order the form offers them. */
    public const array LINES = [
        'alone' => 'On their own',
        'withGuardian' => 'With a guardian',
        'notAtAll' => 'Not at all',
    ];

    /**
     * The pricing levels offered, those retired left out, in their order (EVT-43).
     *
     * @param  list<PricingLevel>  $levels  The levels the API answered.
     * @return list<PricingLevel>
     */
    public static function offered(array $levels): array
    {
        return array_values(array_filter($levels, static fn (PricingLevel $level): bool => ! $level->retired));
    }

    /**
     * One of the three prices of a record's pricing levels as a list shows it: the one level's, or, where it
     * offers several, the least of them, as "from" that amount; "Not set" where no level states it.
     *
     * @param  list<PricingLevel>  $levels  The levels the API answered.
     * @param  string  $which  `memberPrice`, `nonmemberPrice` or `materialsFee`.
     */
    public static function across(array $levels, string $which): string
    {
        $offered = self::offered($levels);
        $prices = array_values(array_filter(array_map(static fn (PricingLevel $level): ?Money => $level->{$which}, $offered), static fn (?Money $price): bool => $price !== null));
        if (count($offered) <= 1) {
            $one = $offered[0] ?? null;

            return $which === 'materialsFee' ? self::fee($one?->materialsFee) : self::price($one?->{$which});
        }
        if ($prices === []) {
            return $which === 'materialsFee' ? self::fee(null) : self::NOT_SET;
        }
        usort($prices, static fn (Money $a, Money $b): int => $a->amount <=> $b->amount);
        $lowest = $which === 'materialsFee' ? self::fee($prices[0]) : self::price($prices[0]);

        return 'From '.$lowest;
    }

    /**
     * A pricing level's prices as one line: its member's price, its nonmember's price where it has one, its
     * materials fee where it has one, and its number where it has one.
     *
     * @param  PricingLevel  $level  The level.
     */
    public static function levelPrices(PricingLevel $level): string
    {
        $parts = ['Member '.self::price($level->memberPrice)];
        if ($level->nonmemberPrice !== null) {
            $parts[] = 'nonmember '.self::price($level->nonmemberPrice);
        }
        if ($level->materialsFee !== null && $level->materialsFee->amount > 0) {
            $parts[] = 'materials '.self::fee($level->materialsFee);
        }
        if ($level->limit !== null) {
            $parts[] = 'at most '.$level->limit;
        }

        return implode(', ', $parts);
    }

    /**
     * A program's price as a page shows it.
     *
     * @param  ?Money  $price  The price the API answered; null for not set.
     */
    public static function price(?Money $price): string
    {
        if ($price === null) {
            return self::NOT_SET;
        }

        return $price->amount === 0 ? 'Free' : MoneyAmount::shown($price->amount, $price->currency);
    }

    /**
     * A program's materials fee as a page shows it.
     *
     * @param  ?Money  $fee  The fee the API answered; null for none.
     */
    public static function fee(?Money $fee): string
    {
        return $fee === null || $fee->amount === 0 ? 'None' : MoneyAmount::shown($fee->amount, $fee->currency);
    }

    /**
     * A program's length of a class as a page shows it: hours and minutes, and seconds where there are any.
     *
     * @param  ?int  $seconds  The length the API answered; null for not set.
     */
    public static function length(?int $seconds): string
    {
        if ($seconds === null) {
            return self::NOT_SET;
        }
        $parts = [];
        foreach (['hour' => 3600, 'minute' => 60, 'second' => 1] as $unit => $size) {
            $count = intdiv($seconds, $size);
            $seconds %= $size;
            if ($count > 0) {
                $parts[] = $count.' '.$unit.($count === 1 ? '' : 's');
            }
        }

        return $parts === [] ? '0 minutes' : implode(' ', $parts);
    }

    /**
     * A record's seats as a page shows them (EVT-43): its own number; where its levels hold the numbers,
     * the one level's, or each level's joined, as the levels' table says them ("6 and no limit"); and "No
     * limit" where neither has one.
     *
     * @param  ?int  $seats  The record's seats the API answered; null for none of its own.
     * @param  list<PricingLevel>  $levels  Its levels the API answered.
     */
    public static function seats(?int $seats, array $levels): string
    {
        if ($seats !== null) {
            return (string) $seats;
        }
        $limits = array_map(static fn (PricingLevel $level): ?int => $level->limit, self::offered($levels));

        return array_filter($limits, static fn (?int $limit): bool => $limit !== null) === [] ? 'No limit' : PricingLevelForm::totalWords($limits);
    }

    /**
     * Until when a person changes their own option, as a program's page and a session's say it (EVT-44).
     *
     * @param  ?int  $hours  The hours before the session starts; null where a person may not.
     */
    public static function optionChange(?int $hours): string
    {
        return match (true) {
            $hours === null => 'Not by the person',
            $hours === 1 => 'Until 1 hour before',
            default => "Until {$hours} hours before",
        };
    }

    /**
     * The day a class starts where the organization is, as the list of programs shows it: the day of the month, the month in short and the year.
     *
     * @param  \DateTimeInterface  $startsAt  When it starts, as the API gave it.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function day(\DateTimeInterface $startsAt, \DateTimeZone $zone): string
    {
        return \DateTimeImmutable::createFromInterface($startsAt)->setTimezone($zone)->format(self::DAY_SHOWN);
    }

    /**
     * Whether a program's count of instructors is drawn in the warning tone: at one or none.
     *
     * @param  int  $count  How many instructors it has.
     */
    public static function fewInstructors(int $count): bool
    {
        return $count <= 1;
    }

    /**
     * An age band, from the ages it runs between: "Under 12", "12 to 17", "18 and over".
     *
     * @param  int  $fromAge  The age the band starts at.
     * @param  ?int  $untilAge  The first age past the band; null for the last band.
     */
    public static function band(int $fromAge, ?int $untilAge): string
    {
        if ($untilAge === null) {
            return $fromAge === 0 ? 'Every age' : $fromAge.' and over';
        }
        if ($fromAge === 0) {
            return 'Under '.$untilAge;
        }

        return $untilAge - 1 === $fromAge ? 'Age '.$fromAge : $fromAge.' to '.($untilAge - 1);
    }

    /**
     * A band's line as a page shows it: whether a person of the band may attend a class of the program.
     *
     * @param  AgeLine|string  $line  The line the API answered.
     */
    public static function line(AgeLine|string $line): string
    {
        $value = $line instanceof AgeLine ? $line->value : $line;

        return self::LINES[$value] ?? Words::of($value);
    }
}
