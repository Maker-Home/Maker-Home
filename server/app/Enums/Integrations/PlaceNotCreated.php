<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\PlaceMemberKeeper;

/**
 * Why a {@see PlaceMemberKeeper} did not create a place (docs/design.md D288).
 */
enum PlaceNotCreated: string
{
    /** A place already has the name. */
    case NameTaken = 'nameTaken';

    /** The outside system does not take the name, or does not let the transport create a place. */
    case NotAllowed = 'notAllowed';
}
