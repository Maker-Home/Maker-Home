<?php

declare(strict_types=1);

namespace App\Enums\DirectorySyncs;

/**
 * A change to a directory sync's members that the chat service can refuse (docs/design.md SLK-4).
 */
enum DirectorySyncChange: string
{
    /** Adding a person who qualifies. */
    case Add = 'add';

    /** Removing a person who no longer qualifies. */
    case Remove = 'remove';
}
