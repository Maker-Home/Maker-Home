<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Sessions\Session;
use App\Support\Memberships\Money;

/**
 * When an event takes guests (docs/design.md R569): only where a guest can never be billed or held to a
 * rule, so where a person registers here, no pricing level has a price or a materials fee above zero, the agreements
 * of its place are not asked, every age line is alone, and a class's program requires no certification before registering
 * (CERT-5), since nobody judges a guest's holdings.
 */
final readonly class GuestRule
{
    /** The most guests one registration may bring. */
    public const int MOST = 8;

    /** The most seats one call takes, people and guests together. */
    public const int MOST_SEATS_A_CALL = 9;

    /**
     * How many guests one registration may bring at an event now: the number set, or 0 while the event, as
     * it is read now, does not take guests, as a class whose program came to ask the agreements of its place
     * or to require a certification.
     *
     * @param  Session  $session  The session.
     * @param  SessionRuleSet  $set  What it is and who can come, as read now.
     * @param  bool  $certificationsRequired  Whether a class's program requires any certification before registering, as read now.
     */
    public static function limitOf(Session $session, SessionRuleSet $set, bool $certificationsRequired): int
    {
        if ($session->guest_limit === 0) {
            return 0;
        }
        $prices = [];
        foreach ($set->offered() as $place => $level) {
            $field = 'pricingLevels.'.$place;
            $prices = [...$prices, $field.'.memberPrice' => $level->memberPrice, $field.'.nonmemberPrice' => $level->nonmemberPrice, $field.'.materialsFee' => $level->materialsFee];
        }
        $inTheWay = self::inTheWay(
            $set->program->registration,
            $prices,
            $set->agreementsAsked,
            $set->whoCanCome->ageLines,
            $certificationsRequired,
        );

        return $inTheWay === [] ? $session->guest_limit : 0;
    }

    /**
     * What stands in the way of guests, by the field of the session that holds it, each with its words.
     *
     * @param  SessionRegistration  $registration  How a person comes.
     * @param  array<string, ?Money>  $prices  The member's and nonmember's price and the materials fee of each pricing level offered, by field.
     * @param  bool  $agreementsAsked  Whether the session asks agreements: its program's, true for a class (EVT-1, R569).
     * @param  AgeLines  $ageLines  Who can come by age.
     * @param  bool  $certificationsRequired  Whether a class's program requires any certification before registering.
     * @return array<string, string> Empty where it takes guests.
     */
    public static function inTheWay(SessionRegistration $registration, array $prices, bool $agreementsAsked, AgeLines $ageLines, bool $certificationsRequired): array
    {
        $fields = [];
        if ($registration !== SessionRegistration::Here) {
            $fields['registration'] = 'Guests come only where people register here.';
        }
        foreach ($prices as $field => $price) {
            if ($price !== null && $price->amount > 0) {
                $fields[$field] = 'Guests come only to an event with nothing to pay.';
            }
        }
        if ($agreementsAsked) {
            $fields['agreementsAsked'] = 'Guests come only to an event that asks no agreements.';
        }
        foreach ($ageLines->all() as $line) {
            if ($line !== AgeLine::Alone) {
                $fields['whoCanCome.ageLines'] = 'Guests come only where everyone may come alone.';
            }
        }
        if ($certificationsRequired) {
            $fields['programId'] = 'Guests come only to a class whose program requires no certification.';
        }

        return $fields;
    }
}
