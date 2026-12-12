<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\ChatChannelMembership;

/**
 * Why a {@see ChatChannelMembership} did not create a chat channel (docs/design.md D288).
 */
enum ChatChannelNotCreated: string
{
    /** A chat channel already has the name. */
    case NameTaken = 'nameTaken';

    /** The outside system does not take the name, or does not let the transport create a chat channel. */
    case NotAllowed = 'notAllowed';
}
