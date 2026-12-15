<?php

declare(strict_types=1);

namespace App\Enums\Registrations;

/**
 * How a message about a registration arrived (docs/design.md EVT-46).
 */
enum RegistrationMessageArrivedBy: string
{
    /** Written on a page of the portal, or sent to the API. */
    case Portal = 'portal';

    /** A reply to a notice of the thread, which a plugin that receives replies handed in. */
    case Reply = 'reply';

    /** The instructor's message to everyone registered, Message the class, written into each thread (EVT-11). */
    case SessionMessage = 'sessionMessage';
}
