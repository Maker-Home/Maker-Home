<?php

declare(strict_types=1);

namespace App\Enums\SignIn;

use App\Enums\Catalogue\TokenScope;

/**
 * The types of single-purpose link (docs/design.md SEC-32, API-19, API-20): a link sent in a message that
 * is exchanged for a token of one scope, issued for one record. Whether a link still works is derived from
 * what it is for: the part that owns the record says whether it still stands. A hand-over is no link: its
 * token is issued for the person, and is the sign-in part's own.
 */
enum SinglePurposeLinkType: string
{
    /** Pays what is overdue on one case of a failed payment (PAY-23). */
    case PayOverdue = 'payOverdue';

    /** Confirms one subscription to a mailing list, asked for from an address (MSG-5). */
    case ConfirmSubscription = 'confirmSubscription';

    /** Manages the mailing list subscriptions of one address (MSG-5). */
    case ManageSubscriptions = 'manageSubscriptions';

    /** Reads and cancels one registration for a session, from its confirmation (EVT-4). */
    case ManageRegistration = 'manageRegistration';

    /** Proves the address a registration's confirmation was sent to (EVT-4). */
    case ConfirmRegistrationAddress = 'confirmRegistrationAddress';

    /** Reads one place on a session's waitlist, leaves it, and takes a seat offered to it (EVT-31). */
    case WaitlistEntry = 'waitlistEntry';

    /** Reads one invitation to take a place on a plan, and accepts or declines it (MEM-2, D271). */
    case MembershipInvitation = 'membershipInvitation';

    /** Reads one signature request, and signs its agreement through it, at a session's check-in (AGR-6). */
    case SignatureRequest = 'signatureRequest';

    /** Reads one no-show and appeals it, once, from the no-show's notice (EVT-22). */
    case NoShowAppeal = 'noShowAppeal';

    /** Reads one session review and answers it, once, from the notice that asks for it (EVT-47). */
    case SessionReview = 'sessionReview';

    /**
     * The scope of the token a link of this type is exchanged for.
     */
    public function scope(): TokenScope
    {
        return match ($this) {
            self::PayOverdue => TokenScope::PayLink,
            self::ConfirmSubscription => TokenScope::ConfirmSubscriptionLink,
            self::ManageSubscriptions => TokenScope::SubscriptionsLink,
            self::ManageRegistration => TokenScope::ManageRegistrationLink,
            self::ConfirmRegistrationAddress => TokenScope::ConfirmRegistrationAddressLink,
            self::WaitlistEntry => TokenScope::WaitlistEntryLink,
            self::MembershipInvitation => TokenScope::MembershipInvitationLink,
            self::SignatureRequest => TokenScope::SignatureRequestLink,
            self::NoShowAppeal => TokenScope::NoShowAppealLink,
            self::SessionReview => TokenScope::SessionReviewLink,
        };
    }

    /**
     * The type of record a link of this type is issued for: its token's subject.
     */
    public function subject(): SinglePurposeLinkSubject
    {
        return match ($this) {
            self::PayOverdue => SinglePurposeLinkSubject::RecoveryCase,
            self::ConfirmSubscription => SinglePurposeLinkSubject::SubscriptionRequest,
            self::ManageSubscriptions => SinglePurposeLinkSubject::MessageAddress,
            self::ManageRegistration,
            self::ConfirmRegistrationAddress => SinglePurposeLinkSubject::SessionRegistration,
            self::WaitlistEntry => SinglePurposeLinkSubject::SessionWaitlistEntry,
            self::MembershipInvitation => SinglePurposeLinkSubject::MembershipInvitation,
            self::SignatureRequest => SinglePurposeLinkSubject::SignatureRequest,
            self::NoShowAppeal => SinglePurposeLinkSubject::NoShow,
            self::SessionReview => SinglePurposeLinkSubject::SessionReview,
        };
    }
}
