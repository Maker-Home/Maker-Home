<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Contracts\Notifications\NotificationReceivers;
use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Services\Notifications\NoticeValues;
use App\Services\Notifications\Receivers\KeyMakerOfHook;
use App\Services\Notifications\Receivers\MergeReceivers;
use App\Services\Notifications\Receivers\MessageAddressChangeReceivers;
use App\Services\Notifications\Receivers\PersonOfHook;
use App\Services\Notifications\Receivers\RoleHoldersOfEntry;
use App\Services\Notifications\Receivers\SignInAddressChangeReceivers;
use App\Support\Permissions\StartingRoles;

/**
 * The notices of this phase (docs/design.md MSG-2, NTF-3, NTF-5, NTF-9, D127): the security notices,
 * each told to the person it is about, what a merge tells, and what the board is told.
 *
 * None can be switched off, since each is about the person's own security; a changed sign-in address
 * and a reset second factor go on every channel the person has, whatever they chose, since the one
 * channel they chose may be the one an intruder reads; so does a phone set up for the badge (ACC-26), and an
 * access card assigned or unassigned (ACC-18). Each goes at once, by email or a chat direct
 * message, and is filled with the person's name, the organization's name and when it happened. None
 * carries a link. A notice of a person's goes to their sign-in address as well as to the address their
 * messages go to ({@see PersonOfHook}); one about an integration key goes to its maker
 * ({@see KeyMakerOfHook}).
 *
 * The board's role is told, after the fact, of the actions D127 names (NTF-5, SEC-59): someone made a
 * system admin, a key that reads personal data made, a plugin's keys changed, an outgoing webhook set to
 * send personal data to an address it did not go to before, a person's download of personal data, and a
 * schedule made that sends a report holding personal data to the holders of a role; and of a key made
 * that signs people in (API-13, SEC-28), which makes its client's site a place where passwords are rightly
 * typed, named with the client it serves, so that someone beside its maker is told. A schedule's each
 * sending and a key's each pull are not told: the board was told when the schedule and the key were made,
 * and a notice for each would bury the rest (NTF-7). Each holder is told
 * by name, with the name of the person it is about or, for a plugin or a webhook, of the person who
 * did it, and with the id of the role, key, plugin or webhook it is about, so two such actions of one
 * person in one minute are two notices, each saying which. The board's role is found by the key it keeps
 * (R108), never by its name.
 */
final readonly class SecurityNotices
{
    /** What a notice to the board names its record by, at an address nobody confirmed. */
    public const string TYPED_RECORD = 'named on its page';

    /**
     * The parameters a person typed in a notice to the board, with their neutral text: the name of the
     * person, and the name of the role, key, plugin or webhook, which an admin typed.
     */
    private const array TYPED_FOR_ROLES = [...NoticeValues::TYPED, RoleHoldersOfEntry::PERSON => 'A person', RoleHoldersOfEntry::RECORD => self::TYPED_RECORD];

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
                'Hello {name}. The password of your {organization} account was changed at {when}. If you did not change it, tell an admin immediately.'),
            self::notice('security.signInAddressChanged', HookName::SignInAddressChanged, 'Your sign-in address was changed',
                'Hello {name}. The address you sign in to your {organization} account with was changed at {when}. This message goes to the old address and the new one. If you did not ask for it, tell an admin immediately.',
                SignInAddressChangeReceivers::class, everywhere: true),
            self::notice('security.messageAddressChanged', HookName::PersonUpdated, 'The address for your messages was changed',
                'Hello {name}. The email address your {organization} messages go to was changed at {when}. This message goes to that address and to the one you sign in with. If you did not change it, tell an admin immediately.',
                MessageAddressChangeReceivers::class),
            self::notice('security.secondFactorSetUp', HookName::SecondFactorSetUp, 'A second factor was set up',
                'Hello {name}. A second factor was set up on your {organization} account at {when}. If it was not you, tell an admin immediately.'),
            self::notice('security.secondFactorRemoved', HookName::SecondFactorRemoved, 'A second factor was removed',
                'Hello {name}. A second factor was removed from your {organization} account at {when}. If it was not you, tell an admin immediately.'),
            self::notice('security.secondFactorReset', HookName::SecondFactorReset, 'Your second factor was reset',
                'Hello {name}. The second factor of your {organization} account was reset by an admin at {when}. If you did not ask for it, tell an admin immediately.',
                everywhere: true),
            self::notice('security.roleGiven', HookName::RoleGranted, 'You were given a role',
                'Hello {name}. You were given a role in {organization} at {when}. What it lets you do is on your page. A role works only with a second factor: if you have none, you are asked to set one up the next time you sign in.'),
            self::notice('security.roleEnded', HookName::RoleEnded, 'A role of yours ended',
                'Hello {name}. A role you had in {organization} ended at {when}.'),
            self::notice('security.integrationKeyMade', HookName::IntegrationKeyCreated, 'An API key was created',
                'Hello {name}. An API key was created with your {organization} account at {when}. If it was not you, tell an admin immediately.',
                KeyMakerOfHook::class),
            self::notice('security.integrationKeyRevoked', HookName::IntegrationKeyRevoked, 'An API key was revoked',
                'Hello {name}. An API key created with your {organization} account was revoked at {when}.',
                KeyMakerOfHook::class),
            self::notice('security.badgeEnrollmentCreated', HookName::BadgeEnrollmentCreated, 'A phone was set up for your badge',
                'Hello {name}. A phone was set up to show your {organization} badge at {when}. If it was not you, revoke it under Sign-in and security and tell an admin at once.',
                everywhere: true),
            self::notice('security.accessCardAssigned', HookName::AccessCardAssigned, 'An access card was assigned to you',
                'Hello {name}. An access card was assigned to you at {organization} at {when}. If you did not ask for one, tell an admin at once.',
                everywhere: true),
            self::notice('security.accessCardUnassigned', HookName::AccessCardUnassigned, 'An access card of yours was unassigned',
                'Hello {name}. An access card of yours at {organization} was unassigned at {when}, so it stops working. If you did not ask for this, tell an admin at once.',
                everywhere: true),
            self::notice('security.personalTokenRevoked', HookName::PersonalTokenRevoked, 'A personal access token of yours was revoked',
                'Hello {name}. A personal access token of your {organization} account was revoked by an admin at {when}. Scripts that used it stop working. If you did not ask for this, tell an admin.',
                onlyWhen: ['byAnother' => true, 'byIntegrationKey' => false]),
            self::notice('security.personalTokenRevokedByKey', HookName::PersonalTokenRevoked, 'A personal access token of yours was revoked',
                'Hello {name}. A personal access token of your {organization} account was revoked through an API key at {when}. Scripts that used it stop working. If you did not ask for this, tell an admin.',
                onlyWhen: ['byIntegrationKey' => true]),
            self::notice('people.merged', HookName::PersonMerged, 'Your records were merged',
                'Hello {name}. Two records of yours at {organization} were merged into one at {when}. Where one of them signed in with an address of its own, that address no longer signs in. If this is wrong, tell an admin.',
                MergeReceivers::class),
            self::toBoard('board.systemAdminMade', HookName::RoleGranted, ['carriesGlobalAdmin' => true], 'roleId', 'Someone was made a system admin',
                'Hello {name}. {person} was given the role {record}, which makes them a system admin of {organization}, at {when}.'),
            self::toBoard('board.personalDataKeyMade', HookName::IntegrationKeyCreated, ['readsPersonalData' => true], 'integrationKeyId', 'An API key that reads personal data was created',
                'Hello {name}. {person} created the API key {record}, which reads personal data in {organization}, at {when}.'),
            self::toBoard('board.signInKeyMade', HookName::IntegrationKeyCreated, ['firstParty' => true], 'integrationKeyId', 'An API key that signs people in was created',
                'Hello {name}. {person} created the API key {record}, which signs people in to {organization} on its client\'s own site, at {when}. Passwords typed there pass through that site. If this was not agreed, tell a system admin immediately.'),
            self::toBoard('board.pluginSettingsChanged', HookName::PluginChanged, ['keysChanged' => true], 'pluginId', 'A plugin\'s keys were changed',
                'Hello {name}. {person} changed the keys of the plugin {record} of {organization} at {when}.'),
            self::toBoard('board.personalDataToNewAddress', HookName::WebhookSubscriptionChanged, ['personalDataToNewAddress' => true], 'webhookSubscriptionId', 'Personal data goes to a new outside address',
                'Hello {name}. {person} set the outgoing webhook {record} of {organization} to send personal data to an address it did not go to before, at {when}.'),
            self::toBoard('board.personalDataExported', HookName::ReportExported, ['personalDownload' => true], 'exportId', 'Personal data was downloaded',
                'Hello {name}. {person} downloaded the personal data in the report {record} of {organization} at {when}.'),
            self::toBoard('board.personalReportScheduled', HookName::ReportScheduleCreated, ['sendsPersonalData' => true], 'reportScheduleId', 'A report of personal data was scheduled',
                'Hello {name}. {person} scheduled the report {record}, which holds personal data, to be sent to the people with a role in {organization}, at {when}.'),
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
     * @param  array<string, bool>  $onlyWhen  The facts the hook carries when the person is told; empty for every hook of its name.
     */
    private static function notice(string $key, HookName $hook, string $subject, string $body, string $receivers = PersonOfHook::class, bool $everywhere = false, array $onlyWhen = []): NotificationEntry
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
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: NoticeValues::SAMPLES,
            typedParameters: NoticeValues::TYPED,
            onlyWhen: $onlyWhen,
            security: true,
        );
    }

    /**
     * One notice to the board's role about what a hook of the facts given says (D127).
     *
     * @param  string  $key  Its key.
     * @param  HookName  $hook  The hook that causes it.
     * @param  array<string, bool>  $onlyWhen  The facts the hook carries when the board is told.
     * @param  string  $namesRecord  The hook's id of the record it is about, named in the notice by its id.
     * @param  string  $subject  Its subject by email.
     * @param  string  $body  Its body on both channels.
     */
    private static function toBoard(string $key, HookName $hook, array $onlyWhen, string $namesRecord, string $subject, string $body): NotificationEntry
    {
        return new NotificationEntry(
            key: $key,
            hook: $hook,
            receivers: RoleHoldersOfEntry::class,
            audience: Audience::Role,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: [...NoticeValues::SAMPLES, RoleHoldersOfEntry::PERSON => 'Another Person', RoleHoldersOfEntry::RECORD => 'h4Tq9ZsLw2RxK7nVb5McJp'],
            startingRoleKeys: [StartingRoles::keyOf(StartingRoles::BOARD) ?? throw new \LogicException('The board is a starting role with a key.')],
            typedParameters: self::TYPED_FOR_ROLES,
            onlyWhen: $onlyWhen,
            namesRecord: $namesRecord,
        );
    }
}
