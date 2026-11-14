<?php

declare(strict_types=1);

namespace App\Enums\Notifications;

/**
 * How a person's account at a chat transport was tied to them (docs/design.md SLK-2, D149, D193).
 */
enum TiedBy: string
{
    /** The system found it by matching the person's email address. */
    case Match = 'match';

    /** An admin tied it by hand. */
    case Hand = 'hand';

    /** An import tied it, from the account id the other system keeps for the person (MIG-2, D193). */
    case Import = 'import';
}
