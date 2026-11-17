<?php

declare(strict_types=1);

namespace App\Enums\Channels;

/**
 * A change to an automatic channel's members that the chat service can refuse (docs/design.md SLK-4).
 */
enum ChannelChange: string
{
    /** Adding a person who qualifies. */
    case Add = 'add';

    /** Removing a person who no longer qualifies. */
    case Remove = 'remove';
}
