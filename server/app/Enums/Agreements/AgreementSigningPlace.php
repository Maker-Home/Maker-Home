<?php

declare(strict_types=1);

namespace App\Enums\Agreements;

/**
 * Where a signature was given (docs/design.md AGR-2, AGR-5, AGR-7, MIG-2).
 */
enum AgreementSigningPlace: string
{
    /** While joining online, as part of the join (MEM-4). */
    case Joining = 'joining';

    /** In the portal, or through any client, by the person or their guardian signed in. */
    case Portal = 'portal';

    /** On an admin's screen handed over to the person, which reaches only their own forms (ADM-10). */
    case HandOver = 'handOver';

    /** While registering for a session without signing in, signed before the person was on record (AGR-2). */
    case Registering = 'registering';

    /** On paper, recorded afterwards by an admin against the person, with its scan (AGR-7). */
    case Paper = 'paper';

    /** At a session's check-in, on the person's own phone, through a signature request the instructor made (AGR-6). */
    case CheckIn = 'checkIn';

    /** At a check-in tablet, through a signature request the tablet's own key made at a session's check-in (AGR-2, HW-11). */
    case CheckInTablet = 'checkInTablet';

    /** At onboarding, on the person's own phone, through a signature request made for them by an admin who brings them on (MEM-22). */
    case Onboarding = 'onboarding';

    /**
     * Brought by an import from the signature its source holds (MIG-2): the source is the way it was
     * signed, and no person's act here, so no admin, key or tablet is named.
     */
    case Imported = 'imported';
}
