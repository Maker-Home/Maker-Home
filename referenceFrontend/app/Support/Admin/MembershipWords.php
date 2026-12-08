<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Membership;
use App\ApiClient\Money;
use App\ApiClient\Person;
use App\ApiClient\Plan;
use App\ApiClient\PlanTerm;
use App\ApiClient\Standing;
use App\Enums\Tone;
use Carbon\CarbonImmutable;

/**
 * A plan and a membership in the words a treasurer would use, as the admin screens show them: what a plan
 * costs and how often (`$25.00 a month`), how it renews, how many it covers, how long its grace lasts,
 * who may join on it and the lines of its description; a membership's standing as a short label with the kit's colour for it; and a
 * day as a person reads one (`4 Nov 2026`). Every figure is the API's; these only say it. A value a newer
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
     * A day the API gives (year-month-day) as a person reads it: `4 Nov 2026`.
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
        $shown = self::money($price);

        return match ($term) {
            PlanTerm::Monthly => $shown.' a month',
            PlanTerm::Yearly => $shown.' a year',
            default => $shown.' a term',
        };
    }

    /**
     * The word for one term of a plan, as a sentence says it: `month`.
     *
     * @param  PlanTerm|string  $term  The term, or the text of one this client does not know.
     */
    public static function termWord(PlanTerm|string $term): string
    {
        return match ($term) {
            PlanTerm::Monthly => 'month',
            PlanTerm::Yearly => 'year',
            default => 'term',
        };
    }

    /**
     * Under a plan whose first term starts after a course, on the join pages (MEM-24): when the first term
     * starts and that the person is a member from payment. Null for a plan that names no course.
     *
     * @param  Plan  $plan  The plan as the API answered it.
     * @param  ?int  $limitDays  The limit on the first term's start, as the organization's read gives it; null where it could not be read.
     */
    public static function planFirstTerm(Plan $plan, ?int $limitDays): ?string
    {
        if ($plan->firstTermStartsAfterCourse === null) {
            return null;
        }
        $term = self::termWord($plan->term);

        $latest = $limitDays === null ? '' : ", or {$limitDays} days after you join at the latest";

        return "Your first {$term} starts when you complete {$plan->firstTermStartsAfterCourse->name}{$latest}. You are a member from the day you pay.";
    }

    /**
     * When a membership's first term that waits for a course starts, for its member (MEM-24): `Starts when
     * you complete Orientation, or on 4 Nov 2026 at the latest`. Empty for one whose first term does not wait.
     *
     * @param  Membership  $membership  The membership as the API answered it.
     */
    public static function firstTermStarts(Membership $membership): string
    {
        if ($membership->firstTermStartsBy === null) {
            return '';
        }
        $latest = self::day($membership->firstTermStartsBy);

        return $membership->firstTermStartsAfterCourse === null
            ? "Starts on {$latest} at the latest"
            : "Starts when you complete {$membership->firstTermStartsAfterCourse->name}, or on {$latest} at the latest";
    }

    /**
     * A membership's paid-through day as an admin's cell shows it (MEM-24): `After Orientation` for a first term
     * that waits for a course, and the day otherwise.
     *
     * @param  Membership  $membership  The membership as the API answered it.
     * @param  string  $none  What is shown for no day.
     */
    public static function paidThrough(Membership $membership, string $none = '—'): string
    {
        if ($membership->firstTermStartsBy !== null) {
            return 'After '.($membership->firstTermStartsAfterCourse === null ? 'the first term starts' : $membership->firstTermStartsAfterCourse->name);
        }

        return self::day($membership->paidThrough, $none);
    }

    /**
     * The days a line pays for, as a line of an invoice or a bill says them: `4 Nov 2026 to 3 Dec 2026`, or
     * `From 4 Nov 2026` for a membership's first term that waits for a course, whose last day is not fixed
     * yet (MEM-24). Null for a line that pays for no days.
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
     * The last day of a term of a plan started on a day, as the server counts a term from a billing day: the
     * same day a month or a year on, or that month's last day where it has none, less a day.
     *
     * @param  PlanTerm|string  $term  The plan's term, or the text of one this client does not know, read as a month.
     * @param  string  $startsOn  The day it starts, `Y-m-d`.
     */
    public static function termLastDay(PlanTerm|string $term, string $startsOn): string
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $startsOn, 'UTC');
        if (! $day instanceof CarbonImmutable) {
            return $startsOn;
        }

        return ($term === PlanTerm::Yearly ? $day->addYearNoOverflow() : $day->addMonthNoOverflow())->subDay()->format('Y-m-d');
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
        $waiting = $person->paidThrough === null ? array_find($person->memberships ?? [], static fn (Membership $membership): bool => $membership->firstTermStartsBy !== null) : null;

        return $waiting !== null ? self::firstTermStarts($waiting) : self::day($person->paidThrough, $none);
    }

    /**
     * The title of an admin's cell of a first term that waits: the day it starts at the latest. Null for one
     * that does not wait.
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
     * @param  Standing|string  $standing  The standing the API derives, or the text of one this client does not know.
     */
    public static function standing(Standing|string $standing): string
    {
        return match ($standing) {
            Standing::Pending => 'Not started',
            Standing::Good => 'Good standing',
            Standing::Grace => 'Payment late (grace period)',
            Standing::Lapsed => 'Lapsed',
            Standing::Suspended => 'Suspended',
            Standing::Ended => 'Ended',
            default => Words::of($standing),
        };
    }

    /**
     * The tone of a standing's status: green while it counts, amber where it needs a look, red
     * where it has stopped, grey where it is set aside.
     *
     * @param  Standing|string  $standing  The standing the API derives.
     */
    public static function standingTone(Standing|string $standing): Tone
    {
        return match ($standing) {
            Standing::Good => Tone::Success,
            Standing::Grace, Standing::Pending => Tone::Warning,
            Standing::Lapsed, Standing::Suspended => Tone::Danger,
            default => Tone::Neutral,
        };
    }
}
