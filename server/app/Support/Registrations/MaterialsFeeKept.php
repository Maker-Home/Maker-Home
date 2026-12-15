<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Support\Sessions\RegistrationTerms;
use App\Support\Sessions\SessionRuleSet;

/**
 * The one rule of the materials fee kept at a cancel (docs/design.md EVT-7): where a program keeps it for
 * its sessions, a cancel after the full-refund deadline gives back nothing of the
 * materials fee, since the supplies are bought by then, and the seat less the cancellation fee. Until the
 * deadline, wherever the setting is off, and where the organization moved the session after the seat was
 * taken or canceled it (EVT-8), the fee is given back as the seat is. The cancel itself and the answers of a
 * registration both ask it here.
 */
final class MaterialsFeeKept
{
    /**
     * The moment from which a cancel keeps the materials fee: the full-refund deadline; null where it never does.
     *
     * @param  SessionRuleSet  $rules  The session's rules: whether it keeps the fee.
     * @param  RegistrationTerms  $terms  The terms that hold for the registration: its full-refund deadline, and whether the organization moved or canceled the session.
     */
    public static function from(SessionRuleSet $rules, RegistrationTerms $terms): ?\DateTimeImmutable
    {
        if (! $rules->keepsMaterialsFee || $terms->byTheOrganization) {
            return null;
        }

        return $terms->fullRefundUntil;
    }

    /**
     * Whether a cancel at a moment keeps the materials fee: after the deadline, since a cancel at the
     * deadline itself still gives back everything ({@see RegistrationTerms::refundPercentAt()}).
     *
     * @param  SessionRuleSet  $rules  The session's rules.
     * @param  RegistrationTerms  $terms  The terms that hold for the registration.
     * @param  \DateTimeImmutable  $at  The moment of the cancel.
     */
    public static function at(SessionRuleSet $rules, RegistrationTerms $terms, \DateTimeImmutable $at): bool
    {
        $from = self::from($rules, $terms);

        return $from !== null && $at > $from;
    }
}
