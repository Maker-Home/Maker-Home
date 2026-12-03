<?php

declare(strict_types=1);

namespace App\Enums\People;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of a person's read (docs/design.md API-25, R577): what a caller may ask for by name in
 * `include`, answered beside the person under `included`. Each is the first page of a list that has an
 * operation of its own, which goes on from the page's `nextCursor`.
 */
enum PersonInclude: string implements RecordIncludeName
{
    /** The messages sent to the person, newest first, ten to a page, as listPersonMessages lists them. */
    case Messages = 'messages';

    /** The messages admins wrote to the person from their page, newest first, ten to a page, as listPersonAdminMessages lists them. */
    case AdminMessages = 'adminMessages';

    /** Where the person stands in each agreement, by the title each stands at, fifty to a page, as listPersonAgreements lists them. */
    case Agreements = 'agreements';

    /** The identity checks recorded for the person, newest first, fifty to a page, as listIdentityChecks lists them. */
    case IdentityChecks = 'identityChecks';

    /** The person's proofs for a lower price, ended ones included, newest first, fifty to a page, as listPersonProofs lists them. */
    case Proofs = 'proofs';

    /** The person's access cards, newest first, unassigned ones included, fifty to a page, as listAccessCards lists them. */
    case AccessCards = 'accessCards';

    /** The person's certifications the caller may see, revoked ones included, by the certification's name, fifty to a page, as listPersonCertificationHoldings lists them. */
    case CertificationHoldings = 'certificationHoldings';

    /** The signature requests made for the person at onboarding, newest first, fifty to a page, as listPersonSignatureRequests lists them. */
    case SignatureRequests = 'signatureRequests';

    /** The person's holdings of extra items and those they are billed for, ended ones included, the oldest first, fifty to a page, as listPersonRecurringItems lists them. */
    case RecurringItems = 'recurringItems';

    /** The person's sign-in sessions, fifty to a page, as listSignInSessions lists them. Given only to a caller shown the person's private class. */
    case SignInSessions = 'signInSessions';

    /** The person's personal tokens, newest first, fifty to a page, as listPersonalTokens lists them. Given only to a caller shown the person's private class. */
    case PersonalTokens = 'personalTokens';

    /** The person's phones enrolled for the badge, newest first, revoked ones included, fifty to a page, as listBadgeEnrollments lists them. */
    case BadgeEnrollments = 'badgeEnrollments';

    /** The person's registrations for events, canceled ones included, newest first, ten to a page, as listPersonEventRegistrations lists them. */
    case EventRegistrations = 'eventRegistrations';

    /** The person's no-shows, the newest class first, fifty to a page, as listPersonNoShows lists them. */
    case NoShows = 'noShows';

    /**
     * The person's read.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readPerson';
    }
}
