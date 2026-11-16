<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Enums\EventGround\AgeLine;
use App\Enums\Events\EventRegistration;
use App\Models\Events\Event;
use App\Support\EventGround\AgeLines;
use App\Support\Memberships\Money;

/**
 * When an event takes guests (docs/design.md R569): only where a guest can never be billed or held to a
 * rule, so where a person registers here, nothing has a price or a materials fee above zero, no waiver is
 * asked and every age line is alone. Certifications are not built, so they stand in the way of nothing.
 */
final readonly class GuestRule
{
    /** The most guests one registration may bring. */
    public const int MOST = 8;

    /** The most seats one call takes, people and guests together. */
    public const int MOST_SEATS_A_CALL = 9;

    /**
     * How many guests one registration may bring at an event now: the number set, or 0 while the event, as
     * it is read now, does not take guests, as a class whose course came to ask the waiver.
     *
     * @param  Event  $event  The event.
     * @param  EventRuleSet  $set  What it is and who can come, as read now.
     */
    public static function limitOf(Event $event, EventRuleSet $set): int
    {
        if ($event->guest_limit === 0) {
            return 0;
        }
        $inTheWay = self::inTheWay(
            $event->registration,
            ['prices.member' => $event->memberPrice(), 'prices.nonmember' => $event->nonmemberPrice(), 'prices.materialsFee' => $event->materialsFee()],
            $set->waiverAsked,
            $set->whoCanCome->ageLines,
        );

        return $inTheWay === [] ? $event->guest_limit : 0;
    }

    /**
     * What stands in the way of guests, by the field of the event that holds it, each with its words.
     *
     * @param  EventRegistration  $registration  How a person comes.
     * @param  array<string, ?Money>  $prices  The member's and nonmember's price and the materials fee, by field.
     * @param  bool  $waiverAsked  Whether the waiver is asked.
     * @param  AgeLines  $ageLines  Who can come by age.
     * @return array<string, string> Empty where it takes guests.
     */
    public static function inTheWay(EventRegistration $registration, array $prices, bool $waiverAsked, AgeLines $ageLines): array
    {
        $fields = [];
        if ($registration !== EventRegistration::Here) {
            $fields['registration'] = 'Guests come only where people register here.';
        }
        foreach ($prices as $field => $price) {
            if ($price !== null && $price->amount > 0) {
                $fields[$field] = 'Guests come only to an event with nothing to pay.';
            }
        }
        if ($waiverAsked) {
            $fields['waiverAsked'] = 'Guests come only to an event that asks no waiver.';
        }
        foreach ($ageLines->all() as $line) {
            if ($line !== AgeLine::Alone) {
                $fields['whoCanCome.ageLines'] = 'Guests come only where everyone may come alone.';
            }
        }

        return $fields;
    }
}
