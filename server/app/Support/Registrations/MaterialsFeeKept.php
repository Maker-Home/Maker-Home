<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Support\EventGround\RegistrationTerms;
use App\Support\Events\EventRuleSet;

/**
 * The one rule of the materials fee kept at a cancel (docs/design.md EVT-7): where a course, for its
 * classes, or a general event keeps it, a cancel after the time for changing the pricing level (EVT-44)
 * gives back nothing of the materials fee, since the supplies are bought by then, and the seat by the
 * event's terms. Until that time, wherever the setting is off or no time is set, and where the organization
 * moved the event after the seat was taken or canceled it (EVT-8), the fee is given back as the seat is.
 * The cancel itself and the answers of a registration both ask it here.
 */
final class MaterialsFeeKept
{
    /**
     * The moment from which a cancel keeps the materials fee; null where it never does.
     *
     * @param  EventRuleSet  $rules  The event's rules: whether it keeps the fee, and the hours of the time for changing.
     * @param  RegistrationTerms  $terms  The terms that hold for the registration: when its event starts, and whether the organization moved or canceled it.
     */
    public static function from(EventRuleSet $rules, RegistrationTerms $terms): ?\DateTimeImmutable
    {
        $hours = $rules->pricingLevelChangeHoursBefore;
        if (! $rules->keepsMaterialsFee || $hours === null || $terms->startsAt === null || $terms->byTheOrganization) {
            return null;
        }

        return $terms->startsAt->modify("-{$hours} hours");
    }

    /**
     * Whether a cancel at a moment keeps the materials fee.
     *
     * @param  EventRuleSet  $rules  The event's rules.
     * @param  RegistrationTerms  $terms  The terms that hold for the registration.
     * @param  \DateTimeImmutable  $at  The moment of the cancel.
     */
    public static function at(EventRuleSet $rules, RegistrationTerms $terms, \DateTimeImmutable $at): bool
    {
        $from = self::from($rules, $terms);

        return $from !== null && $at >= $from;
    }
}
