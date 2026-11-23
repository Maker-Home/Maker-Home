<?php

declare(strict_types=1);

namespace App\Enums\Announcements;

use App\Enums\Broadcasts\BroadcastChannel;

/**
 * A channel an announcement is sent by to the members in good standing, at its start (docs/design.md
 * MSG-12): the channels of a broadcast that go to people, each the broadcast's own ({@see BroadcastChannel}).
 */
enum AnnouncementChannel: string
{
    /** By email, to every member in good standing. */
    case Email = 'email';

    /** By text, to the members in good standing who agreed to texts. */
    case Text = 'text';
}
