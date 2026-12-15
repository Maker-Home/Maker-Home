<?php

declare(strict_types=1);

namespace App\Enums\Notifications;

/**
 * Where a message to a person came from (docs/design.md MSG-8): worked out from the message's own notification
 * and broadcast, never stored. The part that owns a notification declares its source in the catalogue.
 */
enum MessageSource: string
{
    /** A notice the system sends by itself. */
    case System = 'system';

    /** A message an instructor wrote in a registration's thread. */
    case Instructor = 'instructor';

    /** A message the person's side of a registration wrote in its thread. */
    case Student = 'student';

    /** A message the person who suggested a program wrote in the suggestion's thread, to the stewards of its area. */
    case Member = 'member';

    /** A message an admin wrote to the person. */
    case Admin = 'admin';

    /** A message of a broadcast, an instructor's message to everyone registered for their session among them. */
    case Broadcast = 'broadcast';
}
