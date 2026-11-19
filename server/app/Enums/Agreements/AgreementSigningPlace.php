<?php

declare(strict_types=1);

namespace App\Enums\Agreements;

/**
 * Where a signature was given (docs/design.md AGR-2, AGR-5, AGR-7). The check-in tablet is the events
 * part's, and is added with it.
 */
enum AgreementSigningPlace: string
{
    /** While joining online, as part of the join (MEM-4). */
    case Joining = 'joining';

    /** In the portal, or through any client, by the person or their guardian signed in. */
    case Portal = 'portal';

    /** On an admin's screen handed over to the person, which reaches only their own forms (ADM-10). */
    case HandOver = 'handOver';

    /** While registering for an event without signing in, signed before the person was on record (AGR-2). */
    case Registering = 'registering';

    /** On paper, recorded afterwards by an admin against the person, with its scan (AGR-7). */
    case Paper = 'paper';

    /** At a class's check-in, on the person's own phone, through a signature request the instructor made (AGR-6). */
    case CheckIn = 'checkIn';

    /** At onboarding, on the person's own phone, through a signature request made for them by an admin who brings them on (MEM-22). */
    case Onboarding = 'onboarding';
}
