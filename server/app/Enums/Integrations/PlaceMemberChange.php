<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\PlaceMemberKeeper;

/**
 * What a {@see PlaceMemberKeeper} answers to a change of a place's members that it could ask for
 * (docs/design.md SLK-4).
 */
enum PlaceMemberChange: string
{
    /** The change is made, or was already so. */
    case Done = 'done';

    /** The outside system does not let the transport make it there. */
    case NotAllowed = 'notAllowed';
}
