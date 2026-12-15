<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

/**
 * The people of the sample set, worked out with nothing asked of any service: who each one is, what they
 * hold and what happens to them, so the counts the set promises can be checked before anything is
 * written. The whole set is 150 people; the small one is fifteen of them, one or more of every type.
 *
 * Of the 94 memberships, 72 are in good standing today, 8 in grace, 10 lapsed and 4 pending.
 * They cover 114 people: 49 on the regular plan by the month, one on the weekday daytime plan, 16 on the
 * regular plan by the year, 6 supporting, 32 in twelve family households (eight paid by the month, four by
 * the year), 6 given a membership at no charge and 4 whose joining is not finished. Thirty more took a class and hold no membership, and six are on record
 * with nothing else, two of them likely duplicates of a member by their number. Every lapsed member pays
 * by the month, so each has two terms overdue. Three members are suspended.
 */
final class SampleRoster
{
    /** The place among the members by the month of the one on the weekday daytime plan: the last, in good standing. */
    private const int WEEKDAY_DAYTIME_PLACE = 49;

    /** The starting roles five members hold, by their keys. */
    public const array ROLES = ['boardMember', 'membership', 'treasurer', 'events', 'communications'];

    /**
     * The days before today the unpaid term of some members in grace began, by roster number: members
     * whose cases of a failed payment have come to the admins, each at a step of its own.
     */
    public const array PHASES = [38 => 10, 40 => 9, 65 => 11, 70 => 12];

    /** The roster numbers the small set holds. */
    private const array SMALL = [0, 1, 2, 3, 4, 9, 50, 67, 72, 73, 74, 104, 110, 114, 144];

    /**
     * Everyone, in roster order: the six who sign in among them.
     *
     * @return list<SamplePerson>
     */
    public static function people(): array
    {
        $names = self::names();
        $people = [];
        $next = 0;
        $make = static function (array $details) use (&$people, &$next, $names): void {
            $number = $next++;
            $people[] = new SamplePerson(...[
                'number' => $number,
                'firstName' => $names[$number],
                'age' => 24 + ($number * 7) % 45,
                'phoneEnd' => $number < 98 ? sprintf('%04d', 100 + $number) : null,
                'planKey' => null,
                'standing' => null,
                'assignment' => null,
                'household' => null,
                'payer' => false,
                'guardian' => null,
                'joins' => 0.0,
                'phase' => ($number * 5) % 27,
                'inSmall' => in_array($number, self::SMALL, true),
                ...$details,
                ...(isset(self::PHASES[$number]) ? ['phase' => self::PHASES[$number]] : []),
            ]);
        };

        // The regular plan by the month: 36 in good standing, 5 in grace, 8 lapsed; the last, in good
        // standing, is on the weekday daytime plan, which grants the wood shop alone on weekdays.
        $regular = [SamplePerson::GOOD, SamplePerson::GRACE, SamplePerson::LAPSED, SamplePerson::GOOD, ...array_fill(0, 33, SamplePerson::GOOD), ...array_fill(0, 4, SamplePerson::GRACE), ...array_fill(0, 7, SamplePerson::LAPSED), ...array_fill(0, 2, SamplePerson::GOOD)];
        foreach ($regular as $place => $standing) {
            $make([
                'planKey' => $place === self::WEEKDAY_DAYTIME_PLACE ? 'weekdayDaytime' : 'regularMonthly',
                'standing' => $standing,
                'joins' => self::joining($standing, $place),
                'phase' => self::phaseOf($standing, $place),
                'signsIn' => $place < 4,
                'role' => $place >= 4 && $place < 9 ? self::ROLES[$place - 4] : null,
                'suspended' => in_array($place, [9, 10, 30], true),
                'age' => $place === 11 ? 17 : 24 + ($place * 7) % 45,
                'listed' => $standing === SamplePerson::GOOD && $place < 33 && $place !== 11,
                'photo' => $standing === SamplePerson::GOOD && $place < 12 && $place !== 11,
                // The first member, and some who take classes, so a roster shows the private photo.
                'privatePhoto' => $standing === SamplePerson::GOOD && ($place === 0 || ($place >= 12 && $place < 16)),
                'changesNotices' => $place < 20,
                'signsMemberAgreement' => $place < 30 || $place >= 36,
                'takesSession' => $standing === SamplePerson::GOOD && $place >= 12 && $place < 20,
                'noShows' => match ($place) {
                    20 => 2,
                    21 => 3,
                    22 => 1,
                    default => 0,
                },
                'inCredit' => $place === 23 || $place === 24,
            ]);
        }
        // The regular plan by the year: 15 in good standing, one in grace.
        foreach ([...array_fill(0, 15, SamplePerson::GOOD), SamplePerson::GRACE] as $place => $standing) {
            $make(['planKey' => 'regularYearly', 'standing' => $standing, 'joins' => self::joining($standing, $place), 'phase' => $standing === SamplePerson::GRACE ? 6 : ($place * 23) % 330, 'listed' => $place < 4, 'photo' => $place < 2, 'takesSession' => $place === 3 || $place === 4, 'inCredit' => $place === 5]);
        }
        // The supporting plan: four in good standing, one in grace, one lapsed.
        foreach ([SamplePerson::GOOD, SamplePerson::GOOD, SamplePerson::GOOD, SamplePerson::GOOD, SamplePerson::GRACE, SamplePerson::LAPSED] as $place => $standing) {
            $make(['planKey' => 'supporting', 'standing' => $standing, 'joins' => self::joining($standing, $place), 'phase' => self::phaseOf($standing, $place + 50), 'listed' => $place < 2]);
        }
        // Twelve households: eight paid by the month, four by the year; one in grace, one lapsed.
        for ($household = 0; $household < 12; $household++) {
            $standing = match ($household) {
                1 => SamplePerson::GRACE,
                2 => SamplePerson::LAPSED,
                default => SamplePerson::GOOD,
            };
            $monthly = $household < 8;
            $payer = $next;
            $joins = self::joining($standing, $household + 3);
            $make(['planKey' => $monthly ? 'familyMonthly' : 'familyYearly', 'standing' => $standing, 'household' => $household, 'payer' => true, 'joins' => $joins, 'phase' => $monthly ? self::phaseOf($standing, $household + 70) : ($household * 37) % 300, 'signsIn' => $household === 0, 'listed' => $household > 3 && $household < 7, 'age' => 38 + $household]);
            $make(['household' => $household, 'joins' => $joins, 'age' => 36 + $household, 'listed' => $household === 7]);
            if ($monthly) {
                $make(['household' => $household, 'joins' => $joins, 'age' => 8 + $household, 'guardian' => $payer]);
            } elseif ($household < 10) {
                $people[count($people) - 1] = self::asMinorOf($people[count($people) - 1], $payer, 9 + $household - 8);
            }
        }
        // Four given a sponsored membership, and two assigned one to be paid a few days ago, its first term unpaid.
        foreach ([0, 1, 2, 3] as $place) {
            $make(['planKey' => 'regularMonthly', 'standing' => SamplePerson::ASSIGNED, 'assignment' => SamplePerson::SPONSORED, 'joins' => 0.1 + 0.2 * $place, 'listed' => $place < 1]);
        }
        foreach ([0, 1] as $place) {
            $make(['planKey' => 'regularMonthly', 'standing' => SamplePerson::ASSIGNED, 'assignment' => SamplePerson::TO_BE_PAID, 'joins' => 0.985 + 0.01 * $place]);
        }
        // Four whose joining is not finished.
        foreach ([0, 1, 2, 3] as $place) {
            $make(['planKey' => 'regularMonthly', 'standing' => SamplePerson::PENDING, 'joins' => 0.9 + 0.02 * $place]);
        }
        // Thirty who took a class and hold no membership, two of them young with a guardian among them.
        for ($place = 0; $place < 30; $place++) {
            $guardian = match ($place) {
                27 => $next - 1,
                29 => $next - 1,
                default => null,
            };
            $make(['takesSession' => true, 'signsIn' => $place === 0, 'guardian' => $guardian, 'age' => $guardian !== null ? 14 + ($place % 3) : 24 + ($place * 7) % 45]);
        }
        // Six on record with nothing else: two of them share a member's number.
        for ($place = 0; $place < 6; $place++) {
            $make(['joins' => 0.05 + 0.15 * $place, 'phoneEnd' => match ($place) {
                0 => sprintf('%04d', 100 + 12),
                1 => sprintf('%04d', 100 + 52),
                default => null,
            }]);
        }

        return array_values($people);
    }

    /**
     * The people of a size of the set.
     *
     * @param  SampleSize  $size  The size.
     * @return list<SamplePerson>
     */
    public static function of(SampleSize $size): array
    {
        $people = self::people();

        return $size->whole ? $people : array_values(array_filter($people, static fn (SamplePerson $person): bool => $person->inSmall));
    }

    /**
     * Every first name in roster order: the six who sign in at their places, the rest in turn.
     *
     * @return list<string>
     */
    private static function names(): array
    {
        $places = [0 => 0, 1 => 1, 2 => 2, 3 => 3, 72 => 4, 114 => 5];
        $others = SampleSetWords::FIRST_NAMES;
        $names = [];
        for ($number = 0; $number < 150; $number++) {
            $names[] = isset($places[$number]) ? SampleSetWords::SIGN_IN_NAMES[$places[$number]] : (string) array_shift($others);
        }

        return $names;
    }

    /**
     * When a member joins, as a share of the walk: three in five were members when it began, and every
     * member who is not in good standing was; the rest join at a steady rate.
     *
     * @param  string  $standing  Their standing.
     * @param  int  $place  Their place in their group.
     */
    private static function joining(string $standing, int $place): float
    {
        if ($standing !== SamplePerson::GOOD || $place % 5 < 3) {
            return 0.0;
        }

        return round(0.05 + 0.85 * (($place * 13) % 40) / 40, 3);
    }

    /**
     * The days before today a monthly member's term begins: within the grace period for one in grace.
     *
     * @param  string  $standing  Their standing.
     * @param  int  $place  Their place.
     */
    private static function phaseOf(string $standing, int $place): int
    {
        return $standing === SamplePerson::GRACE ? 3 + $place % 7 : ($place * 5) % 27;
    }

    /**
     * A person made young, with a guardian.
     *
     * @param  SamplePerson  $person  The person.
     * @param  int  $guardian  The guardian's roster number.
     * @param  int  $age  Their age today.
     */
    private static function asMinorOf(SamplePerson $person, int $guardian, int $age): SamplePerson
    {
        return new SamplePerson(...[...get_object_vars($person), 'guardian' => $guardian, 'age' => $age]);
    }
}
