<?php

declare(strict_types=1);

namespace App\Enums\Certifications;

/**
 * What a line of the type `certification` in a person's activity says happened (docs/design.md ADM-2,
 * CERT-4, CERT-7, CERT-9).
 */
enum CertificationActivity: string
{
    /** A certification was granted to the person: the first grant of a holding. */
    case Granted = 'granted';

    /** A later grant of a certification the person holds: a renewal, or a grant again after it lapsed. */
    case Renewed = 'renewed';

    /** A certification the person held was revoked, with a reason. */
    case Revoked = 'revoked';
}
