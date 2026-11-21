<?php

declare(strict_types=1);

namespace App\Enums\Permissions;

/**
 * Why a certification a role needs does not count for one holder of the role now (docs/design.md PRM-7,
 * PRM-8, CERT-6, CERT-9): the state of their holding of it, that they never held it, or that the
 * certification is deleted. Worked out at each read and never stored.
 */
enum UnmetNeedReason: string
{
    /** Their holding ran out and can still be renewed. */
    case Expired = 'expired';

    /** Their holding ran out longer ago than it can be renewed, so it is earned again from the start. */
    case Lapsed = 'lapsed';

    /** Their holding was revoked by an admin. */
    case Revoked = 'revoked';

    /** They have never been granted it. */
    case NeverHeld = 'neverHeld';

    /** The certification is deleted, so no holding of it counts, whatever its state. */
    case Deleted = 'deleted';
}
