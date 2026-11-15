<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Enums\Memberships\PlanTerm;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;

/**
 * Days the billing tests count with, from the billing part's own arithmetic.
 */
final class MembershipTermDays
{
    /**
     * The last day of a monthly term that starts on a billing day.
     *
     * @param  BillingDay  $billingDay  The account's billing day.
     * @param  string  $from  The term's first day, `Y-m-d`.
     */
    public static function lastOf(BillingDay $billingDay, string $from): string
    {
        return (new Term($billingDay, PlanTerm::Monthly, $from))->lastDay;
    }

    /**
     * The last day of a yearly term that starts on a billing day.
     *
     * @param  BillingDay  $billingDay  The account's billing day.
     * @param  string  $from  The term's first day, `Y-m-d`.
     */
    public static function lastOfYear(BillingDay $billingDay, string $from): string
    {
        return (new Term($billingDay, PlanTerm::Yearly, $from))->lastDay;
    }

    /**
     * The day before a day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    public static function before(string $day): string
    {
        return Term::addDays($day, -1);
    }

    /**
     * A day some days after another; a negative count goes back.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  int  $days  How many days on.
     */
    public static function after(string $day, int $days): string
    {
        return Term::addDays($day, $days);
    }

    /**
     * The billing day a month before a day, counted from that day: the first day of a monthly term that
     * ends the day before it.
     *
     * @param  string  $day  The day, `Y-m-d`: one whose day of the month every month has.
     */
    public static function monthBefore(string $day): string
    {
        return (new BillingDay($day))->monthsAfter($day, -1);
    }
}
