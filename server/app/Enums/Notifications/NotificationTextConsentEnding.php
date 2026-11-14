<?php

declare(strict_types=1);

namespace App\Enums\Notifications;

/**
 * How a consent to texts was withdrawn (docs/design.md MSG-9).
 */
enum NotificationTextConsentEnding: string
{
    /** Withdrawn through the API: by the person, or by an admin who may withdraw it for them. */
    case Withdrawn = 'withdrawn';

    /** A reply that said stop, from the number consented at, as the text transport reported it. */
    case StopReply = 'stopReply';
}
