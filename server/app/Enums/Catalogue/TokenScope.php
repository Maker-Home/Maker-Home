<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * The scopes of token (docs/design.md API-24): the catalogue `x-catalogues.scopes`. An operation
 * declares the scopes that include it; a public operation, and a call made with a key alone, consult none.
 */
enum TokenScope: string
{
    /** Everything the person may do. What a registered client's tokens carry (API-14, API-24). */
    case Everything = 'everything';

    /**
     * A personal token. It reads its member's own records and acts for the member, with none of the
     * member's roles (API-18).
     */
    case PersonalToken = 'personalToken';

    // The sign-in part: the scopes of a single-purpose link's token and of a hand-over's (SEC-32, SEC-33).

    /**
     * A link that pays what is overdue on one case of a failed payment, and reads that case and its invoices
     * and no other invoice of its payer.
     */
    case PayLink = 'payLink';

    /** A link that confirms one subscription to a mailing list. */
    case ConfirmSubscriptionLink = 'confirmSubscriptionLink';

    /** A link that manages the mailing list subscriptions of one address. */
    case SubscriptionsLink = 'subscriptionsLink';

    /** A link that stops one recurring donation. */
    case StopDonationLink = 'stopDonationLink';

    /** A link that reads and cancels one registration for an event, from its confirmation (EVT-4). */
    case ManageRegistrationLink = 'manageRegistrationLink';

    /** A link that proves the address a registration's confirmation was sent to, and reads nothing (EVT-4). */
    case ConfirmRegistrationAddressLink = 'confirmRegistrationAddressLink';

    /** A link that reads one place on an event's waitlist, leaves it, and takes a seat offered to it (EVT-31). */
    case WaitlistEntryLink = 'waitlistEntryLink';

    /**
     * A link that reads one invitation to take a place on a plan, and accepts or declines it, sent to the
     * address invited (MEM-2, D271).
     */
    case MembershipInvitationLink = 'membershipInvitationLink';

    /**
     * A link that reads one signature request for a person waiting on the waiver at a class's check-in,
     * and signs the waiver through it, sent by email from the instructor's card (AGR-6).
     */
    case SignatureRequestLink = 'signatureRequestLink';

    /**
     * A link that reads one no-show and appeals it once, sent in the no-show's notice to the person
     * registered (EVT-22). It reads no step of the ladder.
     */
    case NoShowAppealLink = 'noShowAppealLink';

    /**
     * A hand-over: the person fills in their own forms on an admin's screen, and reaches nothing
     * else (SEC-33).
     */
    case HandOver = 'handOver';

    /**
     * Whether a token of this scope carries its person's roles.
     */
    public function carriesRoles(): bool
    {
        return match ($this) {
            self::Everything => true,
            self::PersonalToken => false,
            self::PayLink,
            self::ConfirmSubscriptionLink,
            self::SubscriptionsLink,
            self::StopDonationLink,
            self::ManageRegistrationLink,
            self::ConfirmRegistrationAddressLink,
            self::WaitlistEntryLink,
            self::MembershipInvitationLink,
            self::SignatureRequestLink,
            self::NoShowAppealLink,
            self::HandOver => false,
        };
    }

    /**
     * Whether a token of this scope reaches another person's records through a relationship (payer,
     * another adult of the household, guardian): a personal token reaches its member's own alone (API-18).
     */
    public function reachesOthers(): bool
    {
        return match ($this) {
            self::Everything => true,
            self::PersonalToken => false,
            self::PayLink,
            self::ConfirmSubscriptionLink,
            self::SubscriptionsLink,
            self::StopDonationLink,
            self::ManageRegistrationLink,
            self::ConfirmRegistrationAddressLink,
            self::WaitlistEntryLink,
            self::MembershipInvitationLink,
            self::SignatureRequestLink,
            self::NoShowAppealLink,
            self::HandOver => false,
        };
    }

    /**
     * Whether a token of this scope was issued for one record, its subject, and reaches that record and
     * what is under it alone, through `scopeSubject` (API-24, SEC-32, SEC-33): not even its person's own
     * records through `own`. A link's token and a hand-over's are; a token of the scope everything and a
     * personal token are issued for no record. Every scope has an arm, so a scope added to the catalogue
     * is decided here before it reaches anything.
     */
    public function issuedForOneRecord(): bool
    {
        return match ($this) {
            self::Everything, self::PersonalToken => false,
            self::PayLink,
            self::ConfirmSubscriptionLink,
            self::SubscriptionsLink,
            self::StopDonationLink,
            self::ManageRegistrationLink,
            self::ConfirmRegistrationAddressLink,
            self::WaitlistEntryLink,
            self::MembershipInvitationLink,
            self::SignatureRequestLink,
            self::NoShowAppealLink,
            self::HandOver => true,
        };
    }

    /**
     * Whether a client may ask for this scope at the authorization address, which the address checks and
     * the contract's token flow lists: every other scope is given by the operation that issues its token.
     */
    public function grantedAtAuthorizationAddress(): bool
    {
        return $this === self::Everything;
    }

    /**
     * Whether a token of this scope can come with a reauthentication.
     */
    public function canReauthenticate(): bool
    {
        return match ($this) {
            self::Everything => true,
            self::PersonalToken => false,
            self::PayLink,
            self::ConfirmSubscriptionLink,
            self::SubscriptionsLink,
            self::StopDonationLink,
            self::ManageRegistrationLink,
            self::ConfirmRegistrationAddressLink,
            self::WaitlistEntryLink,
            self::MembershipInvitationLink,
            self::SignatureRequestLink,
            self::NoShowAppealLink,
            self::HandOver => false,
        };
    }
}
