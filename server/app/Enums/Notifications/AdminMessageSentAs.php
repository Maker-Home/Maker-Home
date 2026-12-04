<?php

declare(strict_types=1);

namespace App\Enums\Notifications;

/**
 * Whom a message an admin writes to a person is sent as (docs/design.md ADM-2).
 */
enum AdminMessageSentAs: string
{
    /** The admin who wrote it, by their display name. */
    case Admin = 'admin';

    /** The organization's general sender, in the words its setting holds. */
    case Organization = 'organization';
}
