<?php

declare(strict_types=1);

namespace App\Enums\Sessions;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of the read of a session (docs/design.md API-25, R577, EVT-9): what a caller may ask for by name in
 * `include`, answered beside the session under `included`. Each is the first page of a list of the session's that has
 * an operation of its own, which goes on from the page's `nextCursor`.
 */
enum SessionInclude: string implements RecordIncludeName
{
    /** Who is registered for the session, the first registered first, canceled ones included, fifty to a page, as listSessionRegistrations lists them. */
    case Registrations = 'registrations';

    /** When each instructor of the session was to start and end it and when they did, ten to a page, as listSessionTimeEntries lists them: an instructor of it is given their own alone. */
    case TimeEntries = 'timeEntries';

    /** The session's walk-in codes, newest first, ten to a page, as listWalkInCodes lists them. */
    case WalkInCodes = 'walkInCodes';

    /** The session's signature requests, newest first, fifty to a page, as listSessionSignatureRequests lists them. */
    case SignatureRequests = 'signatureRequests';

    /** The open purchases holding seats at the session, fifty to a page, as listSessionPurchases lists them. */
    case Purchases = 'purchases';

    /** The places on the session's waitlist, by joining, in every state, a hundred to a page, as listSessionWaitlistEntries lists them. */
    case WaitlistEntries = 'waitlistEntries';

    /** Every check-in tablet the session's page may point at it, as listSessionCheckInTablets lists them, which it does not page. */
    case CheckInTablets = 'checkInTablets';

    /** The session's access record, newest first, twenty-five to a page, as listSessionAccessRecords lists it: it asks a recent reauthentication. */
    case AccessRecords = 'accessRecords';

    /**
     * The read of an event.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readSession';
    }
}
