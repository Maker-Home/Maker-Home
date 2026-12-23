<?php

declare(strict_types=1);

namespace App\Enums\DirectorySyncs;

/**
 * A change to a directory sync's members that the chat service can refuse (SLK-4).
 */
enum DirectorySyncChange: string
{
    /** Adding a person who qualifies. */
    case Add = 'add';

    /** Removing a person who does not qualify now. */
    case Remove = 'remove';
}
