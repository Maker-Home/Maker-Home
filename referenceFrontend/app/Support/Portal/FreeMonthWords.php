<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\BillingThing;
use App\ApiClient\PlanTerm;
use App\Support\Admin\MembershipWords;

/**
 * The sentence that says how many free months a membership has left (docs/design.md PAY-73), for the
 * member's Billing page and the Billing section of the admin's person page, read from what the API answers:
 * the count, the plan's term and the day the membership is next charged its price. Nothing is worked out:
 * the day is the server's.
 */
final class FreeMonthWords
{
    /**
     * The sentence, for a membership with free months left: on a plan paid by the month, that each covers
     * one renewal; on one paid by the year, that each moves the renewal a month later, and the day it then
     * renews where the server gives it. Where the plan's term was not read, the count alone.
     *
     * @param  int  $left  The free months left, more than none.
     * @param  PlanTerm|string|null  $term  The plan's term; null where it was not read.
     * @param  ?string  $renewsOn  The day the membership is next charged its price (`nextChargedOn`); null where not given.
     * @param  string  $whose  Whose renewal, as the page speaks of the person: "your" or "their".
     */
    public static function left(int $left, PlanTerm|string|null $term, ?string $renewsOn, string $whose): string
    {
        $count = $left === 1 ? '1 free month left.' : $left.' free months left.';
        if ($term === PlanTerm::Monthly) {
            return $count.' Each covers one renewal.';
        }
        if ($term === PlanTerm::Yearly) {
            return $count.' Each moves '.$whose.' renewal one month later.'.($renewsOn === null ? '' : ' Renews on '.MembershipWords::day($renewsOn).'.');
        }

        return $count;
    }

    /**
     * The day a membership is next charged its price, from the things the account bills; null where the
     * account names no such day for it.
     *
     * @param  list<BillingThing>  $things  What the account bills.
     * @param  string  $membershipId  The membership's id.
     */
    public static function renewsOn(array $things, string $membershipId): ?string
    {
        foreach ($things as $thing) {
            if ($thing->forId === $membershipId) {
                return $thing->nextChargedOn;
            }
        }

        return null;
    }
}
