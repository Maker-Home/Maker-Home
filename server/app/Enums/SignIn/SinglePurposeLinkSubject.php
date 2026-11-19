<?php

declare(strict_types=1);

namespace App\Enums\SignIn;

/**
 * The types of record a single-purpose link is issued for (docs/design.md SEC-32): the subject its token
 * reaches, with what answers that it is under it (API-24).
 */
enum SinglePurposeLinkSubject: string
{
    /** A case of a failed payment. */
    case RecoveryCase = 'recoveryCase';

    /** A request to subscribe an address to a mailing list. */
    case SubscriptionRequest = 'subscriptionRequest';

    /** An address messages go to, with no person needed (R56). */
    case MessageAddress = 'messageAddress';

    /** A recurring item, which a link reaches only where it is a donation's. */
    case RecurringItem = 'recurringItem';

    /** A registration for an event. */
    case EventRegistration = 'eventRegistration';

    /** A place on an event's waitlist. */
    case EventWaitlistEntry = 'eventWaitlistEntry';

    /** An invitation to take a place on a plan. */
    case MembershipInvitation = 'membershipInvitation';

    /** A signature request for a person waiting on the waiver at a class's check-in. */
    case SignatureRequest = 'signatureRequest';

    /**
     * A registration that is a no-show, whose link goes to the person registered, where a registration's
     * own links go to whoever registered it.
     */
    case NoShow = 'noShow';
}
