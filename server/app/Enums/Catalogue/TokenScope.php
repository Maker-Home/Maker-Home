<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

use App\Http\Middleware\CheckScope;
use App\Support\Api\TokenChoice;

/**
 * The scopes of token (docs/design.md API-24): the catalogue `x-catalogues.scopes`. An operation
 * declares the scopes that include it; a public operation, and a call made with a key alone, consult none.
 * The entries of a personal token's choice (API-18) are declared only by the operations open to every
 * personal token ({@see CheckScope::everyPersonalToken()}): any other operation that takes
 * everything falls into one of them by its permission's area and its method ({@see TokenChoice}).
 */
enum TokenScope: string
{
    /**
     * Everything the person may do. What a registered client's tokens carry, and a personal token: an
     * extension of its person's own sign-in (API-14, API-18, API-24).
     */
    case Everything = 'everything';

    // The choice a person makes for a personal token as it is made (API-18): for each area of the permission
    // catalogue one entry for reading and one for changing, which includes that area's reading, and one entry
    // for the person's admin work. A narrowed token carries some of these and never everything.

    /** Read people, their memberships, households and agreements, as far as the person may. */
    case MembersRead = 'membersRead';

    /**
     * Read and change people, their memberships, households and agreements, as far as the person may. Where an operation of it takes a payment from a
     * saved method, money's changing is needed too; a refund or a credit the operation's own rules give back
     * follows the operation.
     */
    case MembersChange = 'membersChange';

    /** Read payments, invoices, refunds and what is owed, as far as the person may. */
    case MoneyRead = 'moneyRead';

    /**
     * Read and change payments, invoices, refunds and what is owed, as far as the person may, and take a
     * payment from a saved method wherever an operation of another area takes one.
     */
    case MoneyChange = 'moneyChange';

    /** Read the calendar, sessions and registrations, as far as the person may. */
    case EventsRead = 'eventsRead';

    /**
     * Read and change the calendar, sessions and registrations, as far as the person may. Where an operation of it takes a payment from a
     * saved method, money's changing is needed too; a refund or a credit the operation's own rules give back
     * follows the operation.
     */
    case EventsChange = 'eventsChange';

    /** Read who is signed off on what, as far as the person may. */
    case CertificationsRead = 'certificationsRead';

    /** Read and change who is signed off on what, as far as the person may. */
    case CertificationsChange = 'certificationsChange';

    /** Read doors, tools, readers and credentials, as far as the person may. */
    case AccessRead = 'accessRead';

    /** Read and change doors, tools, readers and credentials, as far as the person may. */
    case AccessChange = 'accessChange';

    /** Read notifications, mailing lists and chat accounts, as far as the person may. */
    case MessagesRead = 'messagesRead';

    /** Read and change notifications, mailing lists and chat accounts, as far as the person may. */
    case MessagesChange = 'messagesChange';

    /** Read the reports and the exports, as far as the person may. */
    case ReportsRead = 'reportsRead';

    /** Read and change the reports and the exports, as far as the person may. */
    case ReportsChange = 'reportsChange';

    /** Read roles, settings, keys, plugins and the running of the system, as far as the person may. */
    case SystemRead = 'systemRead';

    /** Read and change roles, settings, keys, plugins and the running of the system, as far as the person may. */
    case SystemChange = 'systemChange';

    /**
     * Use what the person's roles give, in the areas the token is also given, while they hold the roles and
     * have a second factor set up. Without it a token carries none of its person's roles.
     */
    case RolePowers = 'rolePowers';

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

    /** A link that reads and cancels one registration for a session, from its confirmation (EVT-4). */
    case ManageRegistrationLink = 'manageRegistrationLink';

    /** A link that proves the address a registration's confirmation was sent to, and reads nothing (EVT-4). */
    case ConfirmRegistrationAddressLink = 'confirmRegistrationAddressLink';

    /** A link that reads one place on a session's waitlist, leaves it, and takes a seat offered to it (EVT-31). */
    case WaitlistEntryLink = 'waitlistEntryLink';

    /**
     * A link that reads one invitation to take a place on a plan, and accepts or declines it, sent to the
     * address invited (MEM-2, D271).
     */
    case MembershipInvitationLink = 'membershipInvitationLink';

    /**
     * A link that reads one signature request for a person waiting to sign at a session's check-in,
     * and signs its agreement through it, sent by email from the instructor's card (AGR-6).
     */
    case SignatureRequestLink = 'signatureRequestLink';

    /**
     * A link that reads one no-show and appeals it once, sent in the no-show's notice to the person
     * registered (EVT-22). It reads no step of the ladder.
     */
    case NoShowAppealLink = 'noShowAppealLink';

    /**
     * A link that reads one session review and answers it once, sent in the notice that asks the person
     * registered for it (EVT-47).
     */
    case SessionReviewLink = 'sessionReviewLink';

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
            self::RolePowers => true,
            self::MembersRead,
            self::MembersChange,
            self::MoneyRead,
            self::MoneyChange,
            self::EventsRead,
            self::EventsChange,
            self::CertificationsRead,
            self::CertificationsChange,
            self::AccessRead,
            self::AccessChange,
            self::MessagesRead,
            self::MessagesChange,
            self::ReportsRead,
            self::ReportsChange,
            self::SystemRead,
            self::SystemChange => false,
            self::PayLink,
            self::ConfirmSubscriptionLink,
            self::SubscriptionsLink,
            self::ManageRegistrationLink,
            self::ConfirmRegistrationAddressLink,
            self::WaitlistEntryLink,
            self::MembershipInvitationLink,
            self::SignatureRequestLink,
            self::NoShowAppealLink,
            self::SessionReviewLink,
            self::HandOver => false,
        };
    }

    /**
     * Whether a token of this scope reaches another person's records through a relationship (payer,
     * another adult of the household, guardian).
     */
    public function isAuthorizedForOthers(): bool
    {
        return match ($this) {
            self::Everything => true,
            self::MembersRead,
            self::MembersChange,
            self::MoneyRead,
            self::MoneyChange,
            self::EventsRead,
            self::EventsChange,
            self::CertificationsRead,
            self::CertificationsChange,
            self::AccessRead,
            self::AccessChange,
            self::MessagesRead,
            self::MessagesChange,
            self::ReportsRead,
            self::ReportsChange,
            self::SystemRead,
            self::SystemChange,
            self::RolePowers => true,
            self::PayLink,
            self::ConfirmSubscriptionLink,
            self::SubscriptionsLink,
            self::ManageRegistrationLink,
            self::ConfirmRegistrationAddressLink,
            self::WaitlistEntryLink,
            self::MembershipInvitationLink,
            self::SignatureRequestLink,
            self::NoShowAppealLink,
            self::SessionReviewLink,
            self::HandOver => false,
        };
    }

    /**
     * Whether a token of this scope was issued for one record, its subject, and reaches that record and
     * what is under it alone, through `scopeSubject` (API-24, SEC-32, SEC-33): not even its person's own
     * records through `own`. A link's token and a hand-over's are; a token of the scope everything is
     * issued for no record. Every scope has an arm, so a scope added to the catalogue
     * is decided here before it reaches anything.
     */
    public function issuedForOneRecord(): bool
    {
        return match ($this) {
            self::Everything => false,
            self::MembersRead,
            self::MembersChange,
            self::MoneyRead,
            self::MoneyChange,
            self::EventsRead,
            self::EventsChange,
            self::CertificationsRead,
            self::CertificationsChange,
            self::AccessRead,
            self::AccessChange,
            self::MessagesRead,
            self::MessagesChange,
            self::ReportsRead,
            self::ReportsChange,
            self::SystemRead,
            self::SystemChange,
            self::RolePowers => false,
            self::PayLink,
            self::ConfirmSubscriptionLink,
            self::SubscriptionsLink,
            self::ManageRegistrationLink,
            self::ConfirmRegistrationAddressLink,
            self::WaitlistEntryLink,
            self::MembershipInvitationLink,
            self::SignatureRequestLink,
            self::NoShowAppealLink,
            self::SessionReviewLink,
            self::HandOver => true,
        };
    }

    /**
     * Whether a client may ask for this scope at the authorization address, which the address checks and
     * the contract's token flow lists: every other scope is given by the operation that issues its token.
     */
    public function grantedAtAuthorizationUrl(): bool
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
            self::MembersRead,
            self::MembersChange,
            self::MoneyRead,
            self::MoneyChange,
            self::EventsRead,
            self::EventsChange,
            self::CertificationsRead,
            self::CertificationsChange,
            self::AccessRead,
            self::AccessChange,
            self::MessagesRead,
            self::MessagesChange,
            self::ReportsRead,
            self::ReportsChange,
            self::SystemRead,
            self::SystemChange,
            self::RolePowers => true,
            self::PayLink,
            self::ConfirmSubscriptionLink,
            self::SubscriptionsLink,
            self::ManageRegistrationLink,
            self::ConfirmRegistrationAddressLink,
            self::WaitlistEntryLink,
            self::MembershipInvitationLink,
            self::SignatureRequestLink,
            self::NoShowAppealLink,
            self::SessionReviewLink,
            self::HandOver => false,
        };
    }

    /**
     * The area of the permission catalogue an entry of a personal token's choice is for (PRM-1); null for
     * everything, for the person's admin work, and for the scope of a link's token or a hand-over's.
     */
    public function area(): ?Area
    {
        return match ($this) {
            self::MembersRead,
            self::MembersChange => Area::Members,
            self::MoneyRead,
            self::MoneyChange => Area::Money,
            self::EventsRead,
            self::EventsChange => Area::Events,
            self::CertificationsRead,
            self::CertificationsChange => Area::Certifications,
            self::AccessRead,
            self::AccessChange => Area::Access,
            self::MessagesRead,
            self::MessagesChange => Area::Messages,
            self::ReportsRead,
            self::ReportsChange => Area::Reports,
            self::SystemRead,
            self::SystemChange => Area::System,
            self::Everything,
            self::RolePowers,
            self::PayLink,
            self::ConfirmSubscriptionLink,
            self::SubscriptionsLink,
            self::ManageRegistrationLink,
            self::ConfirmRegistrationAddressLink,
            self::WaitlistEntryLink,
            self::MembershipInvitationLink,
            self::SignatureRequestLink,
            self::NoShowAppealLink,
            self::SessionReviewLink,
            self::HandOver => null,
        };
    }

    /**
     * Whether an entry of a personal token's choice lets the token change, and not only read, what its area
     * holds: an operation that is not a GET changes.
     */
    public function changes(): bool
    {
        return match ($this) {
            self::MembersChange,
            self::MoneyChange,
            self::EventsChange,
            self::CertificationsChange,
            self::AccessChange,
            self::MessagesChange,
            self::ReportsChange,
            self::SystemChange => true,
            self::MembersRead,
            self::MoneyRead,
            self::EventsRead,
            self::CertificationsRead,
            self::AccessRead,
            self::MessagesRead,
            self::ReportsRead,
            self::SystemRead,
            self::Everything,
            self::RolePowers,
            self::PayLink,
            self::ConfirmSubscriptionLink,
            self::SubscriptionsLink,
            self::ManageRegistrationLink,
            self::ConfirmRegistrationAddressLink,
            self::WaitlistEntryLink,
            self::MembershipInvitationLink,
            self::SignatureRequestLink,
            self::NoShowAppealLink,
            self::SessionReviewLink,
            self::HandOver => false,
        };
    }

    /**
     * Whether the scope is an entry of the choice a person makes for a personal token as it is made
     * (API-18): a token of such entries alone is narrowed, and does only what they include.
     */
    public function isChoice(): bool
    {
        return match ($this) {
            self::MembersRead,
            self::MembersChange,
            self::MoneyRead,
            self::MoneyChange,
            self::EventsRead,
            self::EventsChange,
            self::CertificationsRead,
            self::CertificationsChange,
            self::AccessRead,
            self::AccessChange,
            self::MessagesRead,
            self::MessagesChange,
            self::ReportsRead,
            self::ReportsChange,
            self::SystemRead,
            self::SystemChange,
            self::RolePowers => true,
            self::Everything,
            self::PayLink,
            self::ConfirmSubscriptionLink,
            self::SubscriptionsLink,
            self::ManageRegistrationLink,
            self::ConfirmRegistrationAddressLink,
            self::WaitlistEntryLink,
            self::MembershipInvitationLink,
            self::SignatureRequestLink,
            self::NoShowAppealLink,
            self::SessionReviewLink,
            self::HandOver => false,
        };
    }

    /**
     * The entry of a personal token's choice for reading, or for changing, one area.
     *
     * @param  Area  $area  The area.
     * @param  bool  $changes  Whether it is the entry for changing.
     */
    public static function entry(Area $area, bool $changes): self
    {
        return match ($area) {
            Area::Members => $changes ? self::MembersChange : self::MembersRead,
            Area::Money => $changes ? self::MoneyChange : self::MoneyRead,
            Area::Events => $changes ? self::EventsChange : self::EventsRead,
            Area::Certifications => $changes ? self::CertificationsChange : self::CertificationsRead,
            Area::Access => $changes ? self::AccessChange : self::AccessRead,
            Area::Messages => $changes ? self::MessagesChange : self::MessagesRead,
            Area::Reports => $changes ? self::ReportsChange : self::ReportsRead,
            Area::System => $changes ? self::SystemChange : self::SystemRead,
        };
    }
}
