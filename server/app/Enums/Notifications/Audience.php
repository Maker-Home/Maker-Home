<?php

declare(strict_types=1);

namespace App\Enums\Notifications;

/**
 * Who a notification tells (docs/design.md NTF-1, NTF-5): the person it is about, the person who pays,
 * the holders of a role, or a shared place.
 */
enum Audience: string
{
    /** The person the notification is about. */
    case Person = 'person';

    /** The person who pays for them. */
    case Payer = 'payer';

    /** The holders of a role. */
    case Role = 'role';

    /** A shared place, where nothing personal is sent. */
    case Channel = 'channel';

    /**
     * Whether it tells people one by one, so may carry what is personal (SLK-9).
     */
    public function isPersonal(): bool
    {
        return $this !== self::Channel;
    }
}
