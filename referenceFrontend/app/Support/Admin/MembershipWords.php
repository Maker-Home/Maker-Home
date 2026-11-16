<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Money;
use App\ApiClient\PlanTerm;
use App\ApiClient\Standing;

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

    /** The currencies written with a sign of their own before the amount; any other is written with its code after it. */
    private const array SIGNS = ['USD' => '$', 'CAD' => 'CA$', 'AUD' => 'A$', 'EUR' => '€', 'GBP' => '£'];

    /** How a day is shown: the day, the short month and the year, as a moment is shown on the admin screens. */
    private const string DAY_SHOWN = 'j M Y';

    /**
     * An amount as money reads: `$25.00`, or `2500 JPY` for a currency with no sign of its own here.
     *
     * @param  Money  $money  The amount in minor units, as the API gives it.
     */
    public static function money(Money $money): string
    {
        $sign = self::SIGNS[strtoupper($money->currency)] ?? null;
        if ($sign === null) {
            return MoneyAmount::shown($money->amount, $money->currency);
        }
        $typed = MoneyAmount::typed(abs($money->amount), $money->currency);

        return ($money->amount < 0 ? '-' : '').$sign.$typed;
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
     * The kit's colour for a standing's badge: green while it counts, amber where it needs a look, red
     * where it has stopped, grey where it is set aside.
     *
     * @param  Standing|string  $standing  The standing the API derives.
     * @return string The badge's class.
     */
    public static function standingBadge(Standing|string $standing): string
    {
        return match ($standing) {
            Standing::Good => 'badge bg-success-lt',
            Standing::Grace, Standing::Pending => 'badge bg-warning-lt',
            Standing::Lapsed, Standing::Suspended => 'badge bg-danger-lt',
            default => 'badge bg-secondary-lt',
        };
    }
}
