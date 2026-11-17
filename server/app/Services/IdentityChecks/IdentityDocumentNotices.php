<?php

declare(strict_types=1);

namespace App\Services\IdentityChecks;

use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Services\Notifications\NoticeValues;
use App\Services\Notifications\Receivers\PersonOfHook;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;

/**
 * The identity checks part's notice (docs/design.md SEC-35, NTF-3): the person is told each time the image
 * of their identity document is opened, their own openings included, by email or a chat direct message,
 * at once. It is about their own security, so it cannot be switched off. It names no one who opened it,
 * carries no link and never the image.
 */
final class IdentityDocumentNotices
{
    /** The person is told the image of their identity document was opened. */
    public const string OPENED = 'security.identityDocumentOpened';

    /**
     * Every notice of the part.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $body = 'Hello {name}. The image of your identity document kept by {organization} was opened at {when}. If you do not know why, tell an admin immediately.';

        return [new NotificationEntry(
            key: self::OPENED,
            hook: HookName::IdentityDocumentOpened,
            receivers: PersonOfHook::class,
            audience: Audience::Person,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long('Your identity document was opened', $body), Wording::short($body)],
            samples: NoticeValues::SAMPLES,
            typedParameters: NoticeValues::TYPED,
        )];
    }
}
