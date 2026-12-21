<?php

declare(strict_types=1);

namespace App\Services\Joining;

use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Services\Notifications\NoticeValues;
use App\Services\Notifications\Receivers\EntryDestinations;
use App\Services\Notifications\Receivers\PersonOfHook;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;
use App\Support\Permissions\StartingRoles;

/**
 * The notices a membership's start sends (docs/design.md MSG-2, SLK-5, MEM-5, SLK-3): the welcome to the
 * new member, which says the one thing still ahead of them, an orientation, after which they are given
 * their access card; a new member's welcome posted to the channels an admin chose, which names nobody,
 * since nothing personal goes to a destination; and, sent by {@see ChatInvitations} where a new member has
 * no account at a chat transport in use, the notice that asks the membership role to invite them by hand.
 */
final readonly class JoiningNotices
{
    /** The welcome to the new member. */
    public const string WELCOME = 'joining.welcome';

    /** A new member's welcome, posted to a channel. */
    public const string WELCOME_TO_CHANNEL = 'joining.welcomeToChannel';

    /** The notice that asks the membership role to invite a new member to chat. */
    public const string INVITE_TO_CHAT = 'joining.inviteToChat';

    /**
     * The three, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $welcome = 'Welcome to {organization}, {name}. Your membership has started. One thing is still ahead: an orientation at the space, where you are given your access card and from then on can let yourself in.';
        $toChannel = 'A new member has joined {organization}. Say hello when you see them at the space.';
        $invite = '{name} has joined and has no account in {chatService}. Invite {emailAddress}. {link}';

        return [
            new NotificationEntry(
                key: self::WELCOME,
                hook: HookName::MembershipJoined,
                receivers: PersonOfHook::class,
                audience: Audience::Person,
                group: NotificationGroup::MembershipAndAccount,
                channels: [Channel::Email, Channel::ChatDirectMessage],
                canBeTurnedOff: true,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [Wording::long('Welcome to {organization}', $welcome), Wording::short($welcome)],
                samples: NoticeValues::SAMPLES,
            ),
            new NotificationEntry(
                key: self::WELCOME_TO_CHANNEL,
                hook: HookName::MembershipJoined,
                receivers: EntryDestinations::class,
                audience: Audience::Channel,
                channels: [Channel::ChatChannel],
                canBeTurnedOff: false,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [Wording::short($toChannel)],
                samples: ['organization' => NoticeValues::SAMPLES['organization']],
            ),
            new NotificationEntry(
                key: self::INVITE_TO_CHAT,
                hook: null,
                receivers: null,
                audience: Audience::Role,
                group: NotificationGroup::MembershipAndAccount,
                channels: [Channel::Email, Channel::ChatDirectMessage],
                canBeTurnedOff: false,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [Wording::long('A new member to invite to {chatService}', $invite), Wording::short($invite)],
                samples: ['name' => 'Sample Person', 'chatService' => 'Chat service', 'emailAddress' => 'sample.person@example.org', 'link' => 'https://members.example.org/admin/people/h4Tq9ZsL'],
                startingRoleKeys: [StartingRoles::keyOf(StartingRoles::MEMBERSHIP) ?? throw new \LogicException('The membership role is a starting role with a key.')],
            ),
        ];
    }
}
