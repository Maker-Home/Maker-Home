<?php

declare(strict_types=1);

namespace App\Enums\Notifications;

/**
 * Where a consent to texts was given (docs/design.md MSG-9, ADM-10).
 */
enum NotificationTextConsentPlace: string
{
    /** In the portal, or through any client, by the person signed in. */
    case Portal = 'portal';

    /** On an admin's screen handed over to the person, which reaches only their own forms (ADM-10). */
    case HandOver = 'handOver';
}
