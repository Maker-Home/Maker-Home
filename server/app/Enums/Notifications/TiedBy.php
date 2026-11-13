<?php

declare(strict_types=1);

namespace App\Enums\Notifications;

/**
 * How a person's account at a chat transport was tied to them (docs/design.md SLK-2, D149).
 */
enum TiedBy: string
{
    /** The system found it by matching the person's email address. */
    case Match = 'match';

    /** An admin tied it by hand. */
    case Hand = 'hand';
}
