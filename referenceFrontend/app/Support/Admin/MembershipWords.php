<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Membership;
use App\ApiClient\MembershipStatus;
use App\ApiClient\Money;
use App\ApiClient\Person;
use App\ApiClient\Plan;
use App\ApiClient\PlanTerm;
use App\Enums\Tone;
use App\Support\Portal\MembershipChoices;

/**
 * A plan and a membership in the words a treasurer would use, as the admin screens show them: what a plan
 * costs and how often (`$25.00 a month`), how it renews, how many it covers, how long its grace lasts,
 * who may join on it and the lines of its description; a membership's standing as a short label with the kit's colour for it; and a
 * day as a person reads one, the day, the short month and the year. Every figure is the API's; these only say it. A value a newer
 * server sends that this frontend's client does not know reads as its own words ({@see Words}).
 */
final class MembershipWords
{
    /** Seconds in a day: a grace period is shown in days. */
    private const int DAY = 86400;

    /** Seconds in an hour, for a grace period that is not a whole number of days. */
    private const int HOUR = 3600;

    /** How a day is shown: the day, the short month and the year, as a moment is shown on the admin screens. */
    private const string DAY_SHOWN = 'j M Y';

    /**
     * An amount as money reads ({@see MoneyAmount::shown()}): `$25.00`.
     *
     * @param  Money  $money  The amount in minor units, as the API gives it.
     */
    public static function money(Money $money): string
    {
        return MoneyAmount::shown($money->amount, $money->currency);
    }

    /**
     * A day the API gives (year-month-day) as a person reads it: the day, the short month and the year.
     *
     * @param  ?string  $day  The day, or null where there is none.
     * @param  string  $none  What is shown for no day.
     * @return string The day in words; the text as given where it is not a day.
     */
    public static function day(?string $day, string $none = '—'): string
    {
        if ($day === null || $day === '') {
            return $none;
        }
        $read = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return $read === false || $read->format('Y-m-d') !== $day ? $day : $read->format(self::DAY_SHOWN);
    }

    /**
     * What a plan costs and how often: `$25.00 a month`.
     *
     * @param  Money  $price  The price for one term, in minor units, as the API gives it.
     * @param  PlanTerm|string  $term  The term, or the text of one this client does not know.
     */
    public static function price(Money $price, PlanTerm|string $term): string
    {
        return self::money($price).' '.self::perTerm($term);
    }

    /**
     * How often a plan's price is paid, the words after its amount: `a month`, `a year`.
     *
     * @param  PlanTerm|string  $term  The term, or the text of one this client does not know.
     */
    public static function perTerm(PlanTerm|string $term): string
    {
        return match ($term) {
            PlanTerm::Monthly => 'a month',
            PlanTerm::Yearly => 'a year',
            default => 'a term',
        };
    }

    /**
     * Under a plan whose first term starts after a program, on the join pages (MEM-24): that the membership
     * starts when the program is completed, with the limit's days where one is set, and that the person takes
     * classes and events as a member until then. Null for a plan that names no program.
     *
     * @param  Plan  $plan  The plan as the API answered it.
     * @param  ?int  $limitDays  The limit on the first term's start, as the organization's read gives it; null where none is set or it could not be read.
     */
    public static function planFirstTerm(Plan $plan, ?int $limitDays): ?string
    {
        if ($plan->firstTermStartsAfterProgram === null) {
            return null;
        }
        $latest = $limitDays === null ? '' : ", or {$limitDays} days after you join at the latest";

        return "Your membership starts when you complete {$plan->firstTermStartsAfterProgram->name}{$latest}. Until then you take classes and events as a member.";
    }

    /**
     * When a membership whose first term waits for a program starts, for its member (MEM-24): `Your membership
     * starts when you complete Orientation, or on … at the latest.` with the day, the day only where a limit
     * is set. Empty for one whose first term does not wait.
     *
     * @param  Membership  $membership  The membership as the API answered it.
     */
    public static function firstTermStarts(Membership $membership): string
    {
        $program = $membership->firstTermStartsAfterProgram;
        $latest = $membership->firstTermStartsBy === null ? null : self::day($membership->firstTermStartsBy);
        if ($program === null) {
            return $latest === null ? '' : "Your membership starts on {$latest} at the latest.";
        }

        return "Your membership starts when you complete {$program->name}".($latest === null ? '.' : ", or on {$latest} at the latest.");
    }

    /**
     * A membership's paid-through day as an admin's cell shows it (MEM-24): `Pending until Orientation` for a
     * first term that waits for a program, and the day otherwise.
     *
     * @param  Membership  $membership  The membership as the API answered it.
     * @param  string  $none  What is shown for no day.
     */
    public static function paidThrough(Membership $membership, string $none = '—'): string
    {
        if (MembershipChoices::firstTermWaits($membership)) {
            return 'Pending until '.($membership->firstTermStartsAfterProgram === null ? 'the first term starts' : $membership->firstTermStartsAfterProgram->name);
        }

        return self::day($membership->paidThrough, $none);
    }

    /**
     * The days a line pays for, as a line of an invoice or a bill says them: the first day `to` the last, or
     * `From` the first day alone for a membership's first term that waits for a program, whose last day is not
     * fixed yet (MEM-24). Null for a line that pays for no days.
     *
     * @param  ?string  $startsOn  Its first day.
     * @param  ?string  $endsOn  Its last day, or null for none yet.
     */
    public static function period(?string $startsOn, ?string $endsOn): ?string
    {
        if ($startsOn === null) {
            return null;
        }

        return $endsOn === null ? 'From '.self::day($startsOn) : self::day($startsOn).' to '.self::day($endsOn);
    }

    /**
     * A person's paid-through day as their record answers it, or, where it gives none and a membership that
     * covers them waits for its first term, when that term starts, as Billing says it (MEM-24).
     *
     * @param  Person  $person  The person as the API answered them.
     * @param  string  $none  What is shown for no day.
     */
    public static function personPaidThrough(Person $person, string $none = '—'): string
    {
        $waiting = $person->paidThrough === null ? array_find($person->memberships ?? [], MembershipChoices::firstTermWaits(...)) : null;

        return $waiting !== null ? self::firstTermStarts($waiting) : self::day($person->paidThrough, $none);
    }

    /**
     * The title of an admin's cell of a first term that waits: the day it starts at the latest. Null for one
     * that does not wait, and where no limit is set.
     *
     * @param  Membership  $membership  The membership as the API answered it.
     */
    public static function firstTermLatest(Membership $membership): ?string
    {
        return $membership->firstTermStartsBy === null ? null : 'Starts on '.self::day($membership->firstTermStartsBy).' at the latest';
    }

    /**
     * How a plan renews: `Every month`.
     *
     * @param  PlanTerm|string  $term  The term, or the text of one this client does not know.
     */
    public static function renews(PlanTerm|string $term): string
    {
        return match ($term) {
            PlanTerm::Monthly => 'Every month',
            PlanTerm::Yearly => 'Every year',
            default => Words::of($term),
        };
    }

    /**
     * How many people a plan covers: `1 person`, `3 people`.
     *
     * @param  int  $people  The count the API gives.
     */
    public static function covers(int $people): string
    {
        return $people === 1 ? '1 person' : $people.' people';
    }

    /**
     * A plan's description as the lines a page draws, each as text, with a break between them; the
     * blank lines at either end are left out.
     *
     * @param  ?string  $description  The description the API gives; null for none.
     * @return list<string> Empty for none.
     */
    public static function lines(?string $description): array
    {
        if ($description === null || trim($description) === '') {
            return [];
        }

        return preg_split('/\r\n|\r|\n/', trim($description)) ?: [];
    }

    /**
     * How long a plan's grace lasts after a missed payment: `14 days`, `1 day 2 hours`, `None`.
     *
     * @param  int  $seconds  The grace period the API gives, in seconds.
     */
    public static function grace(int $seconds): string
    {
        if ($seconds <= 0) {
            return 'None';
        }
        $days = intdiv($seconds, self::DAY);
        $hours = intdiv($seconds % self::DAY, self::HOUR);
        $parts = [];
        if ($days > 0) {
            $parts[] = $days === 1 ? '1 day' : $days.' days';
        }
        if ($hours > 0) {
            $parts[] = $hours === 1 ? '1 hour' : $hours.' hours';
        }

        return $parts === [] ? 'Under an hour' : implode(' ', $parts);
    }

    /**
     * Who can join on a plan: anyone, or only a person an admin assigns it to.
     *
     * @param  bool  $publicCanBuy  Whether the public can buy it, as the API says.
     */
    public static function soldTo(bool $publicCanBuy): string
    {
        return $publicCanBuy ? 'Anyone' : 'Assigned by an admin';
    }

    /**
     * A membership's standing as its short label.
     *
     * @param  MembershipStatus|string  $standing  The standing the API derives, or the text of one this client does not know.
     */
    public static function standing(MembershipStatus|string $standing): string
    {
        return match ($standing) {
            MembershipStatus::Pending => 'Not started',
            MembershipStatus::Good => 'Good standing',
            MembershipStatus::Grace => 'Payment late (grace period)',
            MembershipStatus::Lapsed => 'Lapsed',
            MembershipStatus::Suspended => 'Suspended',
            MembershipStatus::Ended => 'Ended',
            default => Words::of($standing),
        };
    }

    /**
     * The tone of a standing's status: green while it counts, amber where it needs a look, red
     * where it has stopped, grey where it is set aside.
     *
     * @param  MembershipStatus|string  $standing  The standing the API derives.
     */
    public static function standingTone(MembershipStatus|string $standing): Tone
    {
        return match ($standing) {
            MembershipStatus::Good => Tone::Success,
            MembershipStatus::Grace, MembershipStatus::Pending => Tone::Warning,
            MembershipStatus::Lapsed, MembershipStatus::Suspended => Tone::Danger,
            default => Tone::Neutral,
        };
    }
}
