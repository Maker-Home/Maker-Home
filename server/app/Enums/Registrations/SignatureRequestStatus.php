<?php

declare(strict_types=1);

namespace App\Enums\Registrations;

/**
 * Where a signature request stands (docs/design.md AGR-6), worked out each time and never stored.
 */
enum SignatureRequestStatus: string
{
    /** The agreement it asks was signed through it. */
    case Signed = 'signed';

    /** It still lets the person sign: it has not run out, they still wait to sign it, the session still takes attendance, its maker still may, and, for a code, no newer code for the same person replaced it. */
    case Open = 'open';

    /** It lets nobody sign any more. */
    case Ended = 'ended';
}
