<?php

declare(strict_types=1);

namespace App\Enums\LegacySubscriptions;

/**
 * Why a payment a payment company reports is held for the treasurer to assign (docs/design.md PAY-55,
 * QUE-3): a payment received is never dropped and never guessed.
 */
enum HeldPaymentReason: string
{
    /** No subscription on record has its id, and nobody here is known by the payer's email address. */
    case MatchesNobody = 'matchesNobody';

    /** The payer's email address is known as more than one person's. */
    case MatchesSeveral = 'matchesSeveral';

    /** The one person it matches has no membership in force for it to pay. */
    case NoMembershipInForce = 'noMembershipInForce';

    /** It is in another currency than the organization's, which the ledger does not take. */
    case OtherCurrency = 'otherCurrency';
}
