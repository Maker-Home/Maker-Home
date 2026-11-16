<?php

declare(strict_types=1);

namespace App\Services\Joining;

use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Services\Notifications\NoticeValues;
use App\Services\Notifications\Receivers\PersonOfHook;
use App\Services\Notifications\Receivers\SharedPlacesOfEntry;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;

/**
 * The two notices a membership's start sends (docs/design.md MSG-2, SLK-5, MEM-5): the welcome to the new
 * member, which says the one thing still ahead of them, an orientation, after which they are given their
 * access card; and a new member's welcome posted to the channels an admin chose, which names nobody, since
 * nothing personal goes to a shared place.
 */
final readonly class JoiningNotices
{
    /** The welcome to the new member. */
    public const string WELCOME = 'joining.welcome';

    /** A new member's welcome, posted to a channel. */
    public const string WELCOME_TO_CHANNEL = 'joining.welcomeToChannel';

    /**
     * The two, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $welcome = 'Welcome to {organization}, {name}. Your membership has started. One thing is still ahead: an orientation at the space, where you are given your access card and from then on can let yourself in.';
        $toChannel = 'A new member has joined {organization}. Say hello when you see them at the space.';

        return [
            new NotificationEntry(
                key: self::WELCOME,
                hook: HookName::MembershipStarted,
                receivers: PersonOfHook::class,
                audience: Audience::Person,
                channels: [Channel::Email, Channel::ChatDirectMessage],
                canBeTurnedOff: true,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [Wording::long('Welcome to {organization}', $welcome), Wording::short($welcome)],
                samples: NoticeValues::SAMPLES,
                typedParameters: NoticeValues::TYPED,
            ),
            new NotificationEntry(
                key: self::WELCOME_TO_CHANNEL,
                hook: HookName::MembershipStarted,
                receivers: SharedPlacesOfEntry::class,
                audience: Audience::Channel,
                channels: [Channel::ChatChannel],
                canBeTurnedOff: false,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [Wording::short($toChannel)],
                samples: ['organization' => NoticeValues::SAMPLES['organization']],
            ),
        ];
    }
}
