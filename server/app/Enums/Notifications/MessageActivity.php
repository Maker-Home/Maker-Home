<?php

declare(strict_types=1);

namespace App\Enums\Notifications;

/**
 * What a line of the type `message` in a person's activity says happened (docs/design.md ADM-2, MSG-8).
 */
enum MessageActivity: string
{
    /** A message was sent to the person: a notification, a broadcast or a test, with how its delivery stands. */
    case Sent = 'sent';
}
