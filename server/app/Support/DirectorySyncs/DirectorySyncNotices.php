<?php

declare(strict_types=1);

namespace App\Support\DirectorySyncs;

use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;
use App\Support\Permissions\StartingRoles;

/**
 * The notices of directory syncs (docs/design.md SLK-4, SLK-9, NTF-3, NTF-5): the person removed from
 * a channel is told, by a notice they cannot turn off, and the membership role is told, once for a person
 * and a channel, when the chat service does not allow a person to be added or removed. No notice is
 * posted in a channel, and none says a person's standing to anyone else (SLK-9). Each is sent by this
 * part, caused by no hook.
 */
final class DirectorySyncNotices
{
    /** The notice to a person removed from a channel. */
    public const string REMOVED = 'directorySyncs.removed';

    /** The notice to the role of a person the chat service did not allow to be removed. */
    public const string NOT_REMOVED = 'directorySyncs.notRemoved';

    /** The notice to the role of a person the chat service did not allow to be added. */
    public const string NOT_ADDED = 'directorySyncs.notAdded';

    /** The parameter that names the person a notice to the role is about. */
    public const string PERSON = 'person';

    /** The made-up link a preview and a test send show. */
    private const string SAMPLE_LINK = 'https://members.example.org/admin/people/h4Tq9ZsL';

    /** The made-up values of the channel's parameters. */
    private const array SAMPLES = ['channelName' => 'sample-channel', 'chatService' => 'Chat service'];

    /**
     * Every entry.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $removed = 'You were removed from the {chatService} channel {channelName}, which is for {people}. You are added again when that is you.';

        return [
            new NotificationEntry(
                key: self::REMOVED,
                hook: null,
                receivers: null,
                audience: Audience::Person,
                group: NotificationGroup::MembershipAndAccount,
                channels: [Channel::Email, Channel::ChatDirectMessage],
                canBeTurnedOff: false,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [Wording::long('You were removed from {channelName}', $removed), Wording::short($removed)],
                samples: [...self::SAMPLES, 'people' => 'members'],
            ),
            self::toRole(
                self::NOT_REMOVED,
                'Remove {person} from {channelName} by hand',
                '{chatService} did not allow {person} to be removed from {channelName}. Remove them by hand. {link}',
            ),
            self::toRole(
                self::NOT_ADDED,
                'Add {person} to {channelName} by hand',
                '{chatService} did not allow {person} to be added to {channelName}. Add them by hand. {link}',
            ),
        ];
    }

    /**
     * One notice to the membership role about a person a change was not allowed for.
     *
     * @param  string  $key  Its key.
     * @param  string  $subject  Its subject by email.
     * @param  string  $body  Its body on both channels.
     *
     * @throws \LogicException When the membership role has lost its starting key, which a test fails.
     */
    private static function toRole(string $key, string $subject, string $body): NotificationEntry
    {
        return new NotificationEntry(
            key: $key,
            hook: null,
            receivers: null,
            audience: Audience::Role,
            group: NotificationGroup::MembershipAndAccount,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: [...self::SAMPLES, self::PERSON => 'Sample Person', 'link' => self::SAMPLE_LINK],
            startingRoleKeys: [StartingRoles::keyOf(StartingRoles::MEMBERSHIP) ?? throw new \LogicException('The membership role is a starting role with a key.')],
        );
    }
}
