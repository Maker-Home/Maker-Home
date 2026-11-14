<?php

declare(strict_types=1);

namespace App\Enums\SignIn;

use App\Enums\Catalogue\TokenScope;

/**
 * The kinds of single-purpose link (docs/design.md SEC-32, API-19, API-20): a link sent in a message that
 * is exchanged for a token of one scope, issued for one record. Whether a link still works is derived from
 * what it is for: the part that owns the record says whether it still stands. A hand-over is no link: its
 * token is issued for the person, and is the sign-in part's own.
 */
enum SinglePurposeLinkKind: string
{
    /** Pays what is overdue on one case of a failed payment (PAY-23). */
    case PayOverdue = 'payOverdue';

    /** Confirms one subscription to a mailing list, asked for from an address (MSG-5). */
    case ConfirmSubscription = 'confirmSubscription';

    /** Manages the mailing list subscriptions of one address (MSG-5). */
    case ManageSubscriptions = 'manageSubscriptions';

    /** Stops one recurring donation (PAY-18). */
    case StopDonation = 'stopDonation';

    /**
     * The scope of the token a link of this kind is exchanged for.
     */
    public function scope(): TokenScope
    {
        return match ($this) {
            self::PayOverdue => TokenScope::PayLink,
            self::ConfirmSubscription => TokenScope::ConfirmSubscriptionLink,
            self::ManageSubscriptions => TokenScope::SubscriptionsLink,
            self::StopDonation => TokenScope::StopDonationLink,
        };
    }

    /**
     * The kind of record a link of this kind is issued for: its token's subject.
     */
    public function subject(): SinglePurposeLinkSubject
    {
        return match ($this) {
            self::PayOverdue => SinglePurposeLinkSubject::RecoveryCase,
            self::ConfirmSubscription => SinglePurposeLinkSubject::SubscriptionRequest,
            self::ManageSubscriptions => SinglePurposeLinkSubject::MessageAddress,
            self::StopDonation => SinglePurposeLinkSubject::Donation,
        };
    }
}
