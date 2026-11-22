<?php

declare(strict_types=1);

namespace App\Enums\Announcements;

/**
 * Who sees an announcement on the website while it is current (docs/design.md MSG-12). Every home of a
 * person signed in shows it either way.
 */
enum AnnouncementWebsiteVisibility: string
{
    /** Everyone: the visitors' home, and every home of a person signed in. */
    case Everyone = 'everyone';

    /** Signed in only: every home of a person signed in, and not the visitors' home. */
    case SignedIn = 'signedIn';
}
