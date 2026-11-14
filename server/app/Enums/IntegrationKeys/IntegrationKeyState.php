<?php

declare(strict_types=1);

namespace App\Enums\IntegrationKeys;

/**
 * Whether a key is accepted now (docs/design.md API-22, PRM-12): derived when asked from when it ends
 * and whether it was revoked, and never stored.
 */
enum IntegrationKeyState: string
{
    /** Accepted: not revoked, and not past its end. */
    case Working = 'working';

    /** Past its end, and not revoked. */
    case Ended = 'ended';

    /** Revoked, whatever its end. */
    case Revoked = 'revoked';
}
