<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Contracts\Notifications\NotificationReceivers;
use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Services\Notifications\NoticeValues;
use App\Services\Notifications\Receivers\MergeReceivers;
use App\Services\Notifications\Receivers\PersonOfHook;
use App\Services\Notifications\Receivers\SignInAddressChangeReceivers;

/**
 * The notices of this phase (docs/design.md MSG-2, NTF-3, NTF-9): the security notices, each told to the
 * person it is about, and what a merge tells. None can be switched off, since each is about the person's
 * own security; a changed sign-in address and a reset second factor go on every channel the person has,
 * whatever they chose, since the one channel they chose may be the one an intruder reads. Each goes at
 * once, by email or a chat direct message, and is filled with the person's name, the organization's name
 * and when it happened. None carries a link.
 */
final readonly class SecurityNotices
{
    /**
     * Every entry.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            self::notice('security.newDevice', HookName::SignInNewDevice, 'A new device signed in to your account',
                'Hello {name}. A device that has not signed in to your {organization} account before did so at {when}. If it was not you, change your password and tell an admin.'),
            self::notice('security.passwordChanged', HookName::PasswordChanged, 'Your password was changed',
                'Hello {name}. The password of your {organization} account was changed at {when}. If you did not change it, tell an admin at once.'),
            self::notice('security.signInAddressChanged', HookName::SignInAddressChanged, 'Your sign-in address was changed',
                'Hello {name}. The address you sign in to your {organization} account with was changed at {when}. This message goes to the old address and the new one. If you did not ask for it, tell an admin at once.',
                SignInAddressChangeReceivers::class, everywhere: true),
            self::notice('security.secondFactorSetUp', HookName::SecondFactorSetUp, 'A second factor was set up',
                'Hello {name}. A second factor was set up on your {organization} account at {when}. If it was not you, tell an admin at once.'),
            self::notice('security.secondFactorRemoved', HookName::SecondFactorRemoved, 'A second factor was removed',
                'Hello {name}. A second factor was removed from your {organization} account at {when}. If it was not you, tell an admin at once.'),
            self::notice('security.secondFactorReset', HookName::SecondFactorReset, 'Your second factor was reset',
                'Hello {name}. The second factor of your {organization} account was reset by an admin at {when}. If you did not ask for it, tell an admin at once.',
                everywhere: true),
            self::notice('security.roleGiven', HookName::RoleGranted, 'You were given a role',
                'Hello {name}. You were given a role in {organization} at {when}. What it lets you do is on your page.'),
            self::notice('security.roleEnded', HookName::RoleEnded, 'A role of yours ended',
                'Hello {name}. A role you held in {organization} ended at {when}.'),
            self::notice('security.integrationKeyMade', HookName::IntegrationKeyCreated, 'An integration key was made',
                'Hello {name}. An integration key was made with your {organization} account at {when}. If it was not you, tell an admin at once.'),
            self::notice('security.integrationKeyRevoked', HookName::IntegrationKeyRevoked, 'An integration key was revoked',
                'Hello {name}. An integration key made with your {organization} account was revoked at {when}.'),
            self::notice('people.merged', HookName::PersonMerged, 'Your records were merged',
                'Hello {name}. Two records of yours at {organization} were made into one at {when}. Where one of them signed in with an address of its own, that address no longer signs in. If this is wrong, tell an admin.',
                MergeReceivers::class),
        ];
    }

    /**
     * One notice to the person a hook is about, by email or a chat direct message.
     *
     * @param  string  $key  Its key.
     * @param  HookName  $hook  The hook that causes it.
     * @param  string  $subject  Its subject by email.
     * @param  string  $body  Its body on both channels.
     * @param  class-string<NotificationReceivers>  $receivers  Who it tells.
     * @param  bool  $everywhere  Whether it goes on every channel the person has.
     */
    private static function notice(string $key, HookName $hook, string $subject, string $body, string $receivers = PersonOfHook::class, bool $everywhere = false): NotificationEntry
    {
        return new NotificationEntry(
            key: $key,
            hook: $hook,
            receivers: $receivers,
            audience: Audience::Person,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: $everywhere,
            timing: Timing::AtOnce,
            defaults: [new Wording(Channel::Email, $subject, $body), new Wording(Channel::ChatDirectMessage, null, $body)],
            samples: NoticeValues::SAMPLES,
        );
    }
}
