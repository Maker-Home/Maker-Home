<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddresses;
use App\Contracts\People\Suspensions;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Enums\People\NotWorkingReason;
use App\Enums\People\SignInAddressOutcome;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Models\People\SignInAddressCheck;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Notifications\DoNotSendList;
use App\Services\Notifications\NotificationWordings;
use App\Services\Notifications\Receivers\RoleHoldersOfEntry;
use App\Services\Notifications\Receivers\SharedPlacesOfEntry;
use App\Services\Permissions\HoldingsMemo;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Services\SignIn\ClientService;
use App\Support\ActedBy;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\SecurityNotices;
use App\Support\Notifications\SharedPlace;
use App\Support\Notifications\Wording;
use App\Support\People\DetailsChange;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use App\Support\System\AlertHandler;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * Who each notice tells (docs/design.md MSG-2, NTF-1, NTF-5, NTF-9, MEM-14, SEC-14, SLK-9, D127): a
 * person's security notice reaches their sign-in address as well as the address their messages go to,
 * which a session can change unconfirmed, and a changed message address is told there; a notice about a
 * key reaches its maker, never whoever caused the hook; a merge tells both sign-in addresses whichever is
 * kept; the board's role is told of a new system admin, a key that reads personal data, a plugin's
 * settings changed and personal data sent to a new outside address; and a post
 * reaches the shared places an admin set, while a notice to people never reaches one.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class NoticeReceiversTest extends NotificationsTestCase
{
    public function test_a_security_notice_reaches_the_sign_in_address_after_the_message_address_was_changed(): void
    {
        $this->transport();
        $person = $this->people->withSignIn();
        $signIn = (string) $this->app->make(SignInAddresses::class)->of($person)?->value;
        $intruders = 'elsewhere-'.bin2hex(random_bytes(4)).'@example.org';
        DB::transaction(fn (): Person|Refusal => $this->app->make(PersonRecords::class)->changeDetails($person, new DetailsChange(changesEmail: true, email: $intruders)));
        $this->assertTrue($this->app->make(PersonRecords::class)->confirmEmail($person, $intruders), 'Until its link is pressed the address takes nothing but that link (MEM-21).');

        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));

        $this->assertCount(1, $this->outbox->to($intruders));
        $this->assertCount(1, $this->outbox->to($signIn), 'The sign-in address hears of it as well.');
        $this->assertStringContainsString('Hello '.$person->display_name.'.', $this->outbox->to($signIn)[0]->text, 'The sign-in address is the person\'s, so it carries their name.');
        $this->assertStringContainsString('Hello '.$person->display_name.'.', $this->outbox->to($intruders)[0]->text, 'A confirmed address is known to be the person\'s.');
    }

    public function test_a_first_sign_in_address_of_a_new_account_tells_nobody_and_one_given_after_an_id_check_or_a_change_tells_as_before(): void
    {
        $this->transport();
        $signIns = $this->app->make(SignInAddresses::class);
        $joined = $this->people->person();
        $first = 'first-'.bin2hex(random_bytes(4)).'@example.org';
        $this->assertSame(SignInAddressOutcome::Changed, $signIns->giveFirst($joined, $first));
        $this->listen($this->lastHook(HookName::SignInAddressChanged));
        $this->assertSame([], $this->outbox->carried, 'A new account given its first address is not told that it changed.');

        $given = $this->people->person();
        $checked = 'checked-'.bin2hex(random_bytes(4)).'@example.org';
        $check = $signIns->recordIdSeen($given, 'Passport', ActedBy::person($this->people->person()), $checked, false);
        $this->assertInstanceOf(SignInAddressCheck::class, $check);
        $this->assertSame(SignInAddressOutcome::Changed, $signIns->changeForAnother($given, $checked, $check));
        $this->listen($this->lastHook(HookName::SignInAddressChanged));
        $this->assertCount(1, $this->outbox->to($checked), 'A first address an admin gives after an ID check is told.');
        $this->assertCount(1, $this->outbox->to($this->emailOf($given)));

        $member = $this->people->withSignIn();
        $old = (string) $signIns->of($member)?->value;
        $moved = 'moved-'.bin2hex(random_bytes(4)).'@example.org';
        $this->assertSame(SignInAddressOutcome::Changed, $signIns->changeOwn($member, $moved));
        $this->listen($this->lastHook(HookName::SignInAddressChanged));
        $this->assertCount(1, $this->outbox->to($old), 'A change of an address someone signs in with tells the old address.');
        $this->assertSame('Your sign-in address was changed', $this->outbox->to($moved)[0]->subject);
    }

    public function test_a_changed_message_address_is_told_to_the_sign_in_address_and_another_change_tells_nobody(): void
    {
        $this->transport();
        $person = $this->confirmed($this->people->withSignIn());
        $signIn = (string) $this->app->make(SignInAddresses::class)->of($person)?->value;

        $this->listen($this->hook(HookName::PersonUpdated, ['personId' => $person->public_id], ['phone']));
        $this->assertSame([], $this->outbox->carried, 'A change that is not the email address tells nobody.');
        $this->listen($this->hook(HookName::PersonUpdated, ['personId' => $person->public_id], ['email']));

        $this->assertSame('The address for your messages was changed', $this->outbox->to($signIn)[0]->subject);
        $this->assertCount(1, $this->outbox->to($this->emailOf($person)));
    }

    public function test_a_notice_of_a_person_whose_hook_names_nobody_is_not_sent_to_whoever_caused_it(): void
    {
        $this->transport();
        $causer = $this->people->person();

        try {
            $this->listen($this->hook(HookName::PasswordChanged, [], causedBy: $causer));
            $this->fail('A person\'s notice with nobody named is a defect of its announcer.');
        } catch (\LogicException $named) {
            $this->assertStringContainsString('names no person', $named->getMessage());
        }
        $this->assertSame([], $this->outbox->carried);
    }

    public function test_a_key_revoked_by_another_admin_is_told_to_its_maker_and_not_to_the_admin(): void
    {
        $this->transport();
        $maker = $this->people->person();
        $revoker = $this->people->person();
        $key = $this->app->make(IntegrationKeyService::class)->make('Sample key '.bin2hex(random_bytes(3)), [], null, null, $maker->publicId());

        $this->listen($this->hook(HookName::IntegrationKeyRevoked, ['integrationKeyId' => $key->key->public_id, 'madeByPersonId' => $maker->public_id], causedBy: $revoker));
        $this->travelTo(now()->addMinutes(2));
        $this->listen($this->hook(HookName::IntegrationKeyRevoked, ['integrationKeyId' => $key->key->public_id], causedBy: $revoker));

        $this->assertSame([['email', 'sent'], ['email', 'sent']], $this->channelStates($maker), 'The maker is told, by the hook\'s maker and, where the hook names none, by the key\'s record.');
        $this->assertSame([], $this->messagesOf($revoker));
    }

    public function test_a_merge_that_keeps_the_merged_records_sign_in_tells_both_sign_in_addresses(): void
    {
        $this->transport();
        $kept = $this->confirmed($this->people->withSignIn());
        $merged = $this->people->withSignIn();
        $signIns = $this->app->make(SignInAddresses::class);
        [$keptsOwn, $mergedsOwn] = [(string) $signIns->of($kept)?->value, (string) $signIns->of($merged)?->value];

        $this->listen($this->hook(HookName::PersonMerged, $this->merge($kept, $merged, $merged)));

        $this->assertCount(1, $this->outbox->to($keptsOwn), 'The address released is told.');
        $this->assertCount(1, $this->outbox->to($mergedsOwn), 'The address that now signs in is told.');
        $this->assertCount(1, $this->outbox->to($this->emailOf($kept)));
    }

    public function test_a_merge_of_a_record_with_a_sign_in_into_one_with_none_tells_the_address_it_hands_over(): void
    {
        $this->transport();
        $kept = $this->people->person();
        $merged = $this->people->withSignIn();
        $handedOver = (string) $this->app->make(SignInAddresses::class)->of($merged)?->value;

        $this->listen($this->hook(HookName::PersonMerged, $this->merge($kept, $merged, $merged)));

        $this->assertCount(1, $this->outbox->to($handedOver), 'The sign-in address the person kept now has is told, though no change record names it.');
        $this->assertCount(1, $this->outbox->to($this->emailOf($kept)));
    }

    public function test_the_board_is_told_when_someone_is_made_a_system_admin_and_not_of_another_role(): void
    {
        $this->transport();
        $boardMember = $this->knownPerson();
        $bystander = $this->knownPerson();
        $board = (new Role)->newQuery()->where('starting_key', StartingRoles::keyOf(StartingRoles::BOARD))->whereNull('retired_at')->firstOrFail();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($boardMember, $board, null, ActedBy::system()));
        $newAdmin = $this->people->person(name: 'Sample New Admin');

        $this->listen($this->hook(HookName::RoleGranted, ['personId' => $newAdmin->public_id, 'carriesGlobalAdmin' => false]));
        $this->assertSame([], $this->boardMessages($boardMember), 'A role that is not a system admin\'s tells the board nothing.');
        $roleId = $this->ids->next()->value;
        $this->listen($this->hook(HookName::RoleGranted, ['personId' => $newAdmin->public_id, 'roleId' => $roleId, 'carriesGlobalAdmin' => true]));

        $told = $this->boardMessages($boardMember);
        $this->assertCount(1, $told);
        $this->assertSame('board.systemAdminMade', $told[0]->notification_key);
        $this->assertStringContainsString('Sample New Admin was given the role '.$roleId.', which makes them a system admin', $this->outbox->to($this->emailOf($boardMember))[0]->text);
        $this->assertSame([], $this->boardMessages($bystander), 'Only the board\'s holders are told.');
    }

    public function test_the_board_is_told_after_its_role_is_renamed(): void
    {
        $this->transport();
        $boardMember = $this->boardMember();
        $board = (new Role)->newQuery()->where('starting_key', 'boardMember')->firstOrFail();
        $roles = $this->app->make(RoleService::class);
        $name = $board->name;
        $this->assertInstanceOf(Role::class, $roles->change($board, 'Trustees '.$this->ids->next()->value, null, null, ActedBy::system()));
        try {
            $this->listen($this->hook(HookName::RoleGranted, ['personId' => $this->people->person()->public_id, 'carriesGlobalAdmin' => true]));
        } finally {
            $this->assertInstanceOf(Role::class, $roles->change($board->refresh(), $name, null, null, ActedBy::system()));
        }

        $this->assertSame(['board.systemAdminMade'], array_map(static fn (Message $message): ?string => $message->notification_key, $this->boardMessages($boardMember)), 'The board is found by its key, not its name.');
        $this->assertFalse($this->log->has('error', 'A notice to a role finds no role in use'));
    }

    public function test_a_notice_to_a_role_that_finds_no_role_in_use_goes_to_the_system_admins_and_logs_nothing(): void
    {
        $entry = $this->toRole('aRoleTheSystemNeverStartedWith');
        $admin = $this->knownPerson();
        $this->app->make(SystemAdmins::class)->make($admin);

        $told = $this->toldOf($entry, $this->hook(HookName::RoleGranted, ['personId' => $this->people->person()->public_id]));

        $this->assertContains($admin->public_id, $told);
        $this->assertSame([], $this->errors());
    }

    public function test_the_board_is_told_when_a_key_that_reads_personal_data_is_made(): void
    {
        $this->transport();
        $boardMember = $this->knownPerson();
        $board = (new Role)->newQuery()->where('starting_key', StartingRoles::keyOf(StartingRoles::BOARD))->whereNull('retired_at')->firstOrFail();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($boardMember, $board, null, ActedBy::system()));
        $maker = $this->people->person();

        $this->listen($this->hook(HookName::IntegrationKeyCreated, ['integrationKeyId' => $this->ids->next()->value, 'madeByPersonId' => $maker->public_id, 'readsPersonalData' => false]));
        $this->assertSame([], $this->boardMessages($boardMember));
        $this->listen($this->hook(HookName::IntegrationKeyCreated, ['integrationKeyId' => $this->ids->next()->value, 'madeByPersonId' => $maker->public_id, 'readsPersonalData' => true]));

        $this->assertSame(['board.personalDataKeyMade'], array_map(static fn (Message $message): ?string => $message->notification_key, $this->boardMessages($boardMember)));
    }

    public function test_the_board_is_told_when_a_key_that_signs_people_in_is_made_naming_its_client(): void
    {
        $this->transport();
        $boardMember = $this->boardMember();
        $maker = $this->people->person(name: 'Sample Key Maker');
        $keys = $this->app->make(IntegrationKeyService::class);
        $client = $this->app->make(ClientService::class)->register('Sample Frontend Client', ['https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return'])->client;
        $unmarked = $keys->make('Sample unmarked key', [Permission::SystemCallerAddressState], null, null, $maker->publicId())->key;
        $marked = $keys->make('Sample marked key', [Permission::SystemCallerAddressState, Permission::SystemSignInPass], null, null, $maker->publicId(), $client->public_id)->key;

        $this->listen($this->hook(HookName::IntegrationKeyCreated, ['integrationKeyId' => $unmarked->public_id, 'madeByPersonId' => $maker->public_id, 'readsPersonalData' => false, 'firstParty' => false]));
        $this->assertSame([], $this->boardMessages($boardMember), 'A key that signs nobody in is not told.');
        $this->listen($this->hook(HookName::IntegrationKeyCreated, ['integrationKeyId' => $marked->public_id, 'madeByPersonId' => $maker->public_id, 'readsPersonalData' => false, 'firstParty' => true]));

        $this->assertSame(['board.signInKeyMade'], array_map(static fn (Message $message): ?string => $message->notification_key, $this->boardMessages($boardMember)));
        $texts = array_map(static fn (object $message): string => $message->text, $this->outbox->to($this->emailOf($boardMember)));
        $this->assertStringContainsString("Sample Key Maker created the API key Sample marked key, for the client Sample Frontend Client ({$marked->public_id}), which signs people in", $texts[0]);
    }

    public function test_the_board_is_told_who_changed_a_plugins_keys_and_of_no_other_change(): void
    {
        $this->transport();
        $boardMember = $this->boardMember();
        $changer = $this->people->person(name: 'Sample Plugin Admin');

        $this->listen($this->hook(HookName::PluginChanged, ['pluginId' => $this->ids->next()->value, 'keysChanged' => false], causedBy: $changer));
        $this->assertSame([], $this->boardMessages($boardMember), 'A change that leaves the keys alone is not told.');
        $this->listen($this->hook(HookName::PluginChanged, ['pluginId' => $this->ids->next()->value, 'keysChanged' => true], causedBy: $changer));
        $this->travelTo(now()->addMinutes(2));
        $this->listen($this->hook(HookName::PluginChanged, ['pluginId' => $this->ids->next()->value, 'keysChanged' => true]));

        $this->assertSame(['board.pluginSettingsChanged', 'board.pluginSettingsChanged'], array_map(static fn (Message $message): ?string => $message->notification_key, $this->boardMessages($boardMember)));
        $texts = array_map(static fn (object $message): string => $message->text, $this->outbox->to($this->emailOf($boardMember)));
        $this->assertStringContainsString('Sample Plugin Admin changed the keys of the plugin ', $texts[0]);
        $this->assertStringContainsString(RoleHoldersOfEntry::NOBODY_NAMED.' changed the keys of the plugin ', $texts[1], 'A change no person made still names a doer.');
        $this->assertSame([], $this->messagesOf($changer), 'The person who changed it is not told as the board is.');
    }

    public function test_the_board_is_told_when_a_webhook_sends_personal_data_to_a_new_address_and_of_no_other_change(): void
    {
        $this->transport();
        $boardMember = $this->boardMember();
        $admin = $this->people->person(name: 'Sample Webhook Admin');
        $about = fn (bool $toNewAddress): array => ['webhookSubscriptionId' => $this->ids->next()->value, 'added' => false, 'carriesPersonalData' => true, 'personalDataToNewAddress' => $toNewAddress];

        $this->listen($this->hook(HookName::WebhookSubscriptionChanged, $about(false), ['hooks'], causedBy: $admin));
        $this->assertSame([], $this->boardMessages($boardMember), 'A change that sends nothing to a new address tells the board nothing.');
        $this->listen($this->hook(HookName::WebhookSubscriptionChanged, $about(true), ['address'], causedBy: $admin));

        $this->assertSame(['board.personalDataToNewAddress'], array_map(static fn (Message $message): ?string => $message->notification_key, $this->boardMessages($boardMember)));
        $this->assertStringContainsString('Sample Webhook Admin set the outgoing webhook ', $this->outbox->to($this->emailOf($boardMember))[0]->text);
    }

    public function test_two_board_notices_of_one_person_in_one_minute_are_two_messages_each_naming_its_record(): void
    {
        $this->transport();
        $boardMember = $this->boardMember();
        $changer = $this->people->person(name: 'Sample Plugin Admin');
        $first = $this->ids->next()->value;
        $second = $this->ids->next()->value;

        $this->listen($this->hook(HookName::PluginChanged, ['pluginId' => $first, 'keysChanged' => true], causedBy: $changer));
        $this->listen($this->hook(HookName::PluginChanged, ['pluginId' => $second, 'keysChanged' => true], causedBy: $changer));

        $this->assertCount(2, $this->boardMessages($boardMember), 'Two plugins changed in one minute by one person are two notices.');
        $texts = array_map(static fn (object $message): string => $message->text, $this->outbox->to($this->emailOf($boardMember)));
        $this->assertStringContainsString('the plugin '.$first.' of', $texts[0]);
        $this->assertStringContainsString('the plugin '.$second.' of', $texts[1]);
    }

    public function test_the_board_is_found_by_the_key_its_role_keeps_and_never_by_a_name(): void
    {
        $this->transport();
        $boardMember = $this->boardMember();
        $board = (new Role)->newQuery()->where('starting_key', StartingRoles::keyOf(StartingRoles::BOARD))->whereNull('retired_at')->firstOrFail();
        $roles = $this->app->make(RoleService::class);
        $impostor = $this->knownPerson();
        $named = $roles->create(new RoleDefinition(StartingRoles::BOARD, new AreaLevels(array_fill_keys(array_map(static fn (Area $area): string => $area->value, Area::cases()), Level::None)), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($impostor, $named, null, ActedBy::system()));
        $this->assertInstanceOf(Role::class, DB::transaction(static fn (): mixed => $roles->change($board, 'Renamed board '.bin2hex(random_bytes(3)), null, null, ActedBy::system())));
        try {
            $this->listen($this->hook(HookName::PluginChanged, ['pluginId' => $this->ids->next()->value, 'keysChanged' => true], causedBy: $this->people->person()));
        } finally {
            DB::transaction(static fn (): mixed => $roles->change($board, StartingRoles::BOARD, null, null, ActedBy::system()));
            DB::transaction(static fn (): mixed => $roles->retire($named, ActedBy::system()));
        }

        $this->assertCount(1, $this->boardMessages($boardMember), 'The board renamed is still told.');
        $this->assertSame([], $this->boardMessages($impostor), 'A role an admin made under the board\'s name is not the board.');
    }

    #[Group('slow')]
    public function test_the_boards_one_holder_who_changed_a_plugins_keys_is_not_told_and_the_system_admins_are(): void
    {
        $holder = $this->knownPerson();
        $admin = $this->knownPerson();
        $entry = $this->entry('board.pluginSettingsChanged');

        $this->withOnly($admin, [$holder], function () use ($entry, $holder, $admin): void {
            $told = $this->toldOf($entry, $this->hook(HookName::PluginChanged, ['pluginId' => $this->ids->next()->value, 'keysChanged' => true], causedBy: $holder));

            $this->assertSame([$admin->public_id], $told, 'The notice does not tell only the person it oversees.');
        });
        $this->assertSame([], $this->errors());
    }

    #[Group('slow')]
    public function test_a_second_holder_of_the_board_is_told_and_no_system_admin_is(): void
    {
        $doer = $this->knownPerson();
        $second = $this->knownPerson();
        $admin = $this->knownPerson();
        $entry = $this->entry('board.pluginSettingsChanged');

        $this->withOnly($admin, [$doer, $second], function () use ($entry, $doer, $second): void {
            $told = $this->toldOf($entry, $this->hook(HookName::PluginChanged, ['pluginId' => $this->ids->next()->value, 'keysChanged' => true], causedBy: $doer));

            $this->assertSame([$second->public_id], $told);
        });
        $this->assertSame([], $this->errors());
    }

    #[Group('slow')]
    public function test_the_only_system_admin_of_a_new_install_is_told_they_were_made_one_and_nothing_is_logged(): void
    {
        $admin = $this->knownPerson();
        $entry = $this->entry('board.systemAdminMade');

        $this->withOnly($admin, [], function () use ($entry, $admin): void {
            foreach ([null, $admin] as $causedBy) {
                $told = $this->toldOf($entry, $this->hook(HookName::RoleGranted, ['personId' => $admin->public_id, 'roleId' => $this->ids->next()->value, 'carriesGlobalAdmin' => true], causedBy: $causedBy));

                $this->assertSame([$admin->public_id], $told, 'The one person who could be told is told.');
            }
        });
        $this->assertSame([], $this->errors(), 'An empty board on a new install is no fault.');
    }

    public function test_whom_a_notice_to_a_role_tells_where_its_holders_are_not_enough(): void
    {
        $doer = $this->people->person();
        $holder = $this->people->person();
        $admin = $this->people->person();
        $asked = 0;
        $admins = static function () use ($admin, &$asked): array {
            $asked++;

            return [$admin];
        };
        $everyone = static fn (Person $person): bool => true;
        $only = static fn (Person ...$reached): \Closure => static fn (Person $person): bool => in_array($person, $reached, true);

        $this->assertSame([[$holder], true], RoleHoldersOfEntry::told([$doer, $holder], $admins, $doer->public_id, $everyone));
        $this->assertSame(0, $asked, 'The system admins are asked only when the holders are not enough.');
        $this->assertSame([[$admin], true], RoleHoldersOfEntry::told([$doer], $admins, $doer->public_id, $everyone));
        $this->assertSame([[$holder, $admin], true], RoleHoldersOfEntry::told([$doer, $holder], $admins, $doer->public_id, $only($admin)), 'A holder nobody can reach is still sent it, and is not enough.');
        $this->assertSame([[$holder, $doer], true], RoleHoldersOfEntry::told([$doer, $holder], $admins, $doer->public_id, $only($doer)), 'Where no other can be reached, the doer is.');
        $this->assertSame([[$holder], false], RoleHoldersOfEntry::told([$doer, $holder], $admins, $doer->public_id, $only()));
        $this->assertSame([[$doer], true], RoleHoldersOfEntry::told([$doer], static fn (): array => [], $doer->public_id, $everyone), 'The only holder, who did it, is told.');
        $this->assertSame([[$doer], true], RoleHoldersOfEntry::told([], static fn (): array => [$doer], $doer->public_id, $everyone), 'The only system admin, who did it, is told.');
        $this->assertSame([[], false], RoleHoldersOfEntry::told([], static fn (): array => [], $doer->public_id, $everyone));
        $this->assertSame([[], false], RoleHoldersOfEntry::told([], static fn (): array => [], null, $everyone));
    }

    #[Group('slow')]
    public function test_a_board_holder_whose_address_is_on_the_do_not_send_list_is_not_enough_and_the_system_admins_are_told_too(): void
    {
        $doer = $this->knownPerson();
        $listed = $this->knownPerson();
        $admin = $this->knownPerson();
        $entry = $this->entry('board.pluginSettingsChanged');

        $this->withOnly($admin, [$doer, $listed], function () use ($entry, $doer, $listed, $admin): void {
            $this->assertTrue($this->app->make(DoNotSendList::class)->add($this->emailOf($listed), NotWorkingReason::Bounced, null));
            $told = $this->toldOf($entry, $this->hook(HookName::PluginChanged, ['pluginId' => $this->ids->next()->value, 'keysChanged' => true], causedBy: $doer));

            $this->assertSame([$listed->public_id, $admin->public_id], $told);
        });
        $this->assertSame([], $this->errors());
    }

    public function test_a_board_notice_about_a_person_merged_meanwhile_names_the_person_kept(): void
    {
        $this->transport();
        $boardMember = $this->boardMember();
        $kept = $this->people->withSignIn();
        $merged = $this->people->withSignIn();
        $this->merge($kept, $merged, $kept);

        $this->listen($this->hook(HookName::RoleGranted, ['personId' => $merged->public_id, 'roleId' => $this->ids->next()->value, 'carriesGlobalAdmin' => true]));

        $this->assertCount(1, $this->boardMessages($boardMember));
        $this->assertStringContainsString($kept->display_name.' was given the role', $this->outbox->to($this->emailOf($boardMember))[0]->text);
    }

    public function test_a_board_notice_about_a_person_nobody_can_find_still_goes_and_names_nobody(): void
    {
        $this->transport();
        $boardMember = $this->boardMember();

        $this->listen($this->hook(HookName::RoleGranted, ['personId' => $this->unknownId()->value, 'roleId' => $this->ids->next()->value, 'carriesGlobalAdmin' => true]));

        $this->assertStringContainsString(RoleHoldersOfEntry::NOBODY_NAMED.' was given the role', $this->outbox->to($this->emailOf($boardMember))[0]->text);
        $this->assertContains('The person a notice to a role is about cannot be found; the notice names nobody', array_column(array_filter($this->log->entries(), static fn (array $line): bool => $line['level'] === 'warning'), 'message'));
    }

    public function test_a_board_notice_to_an_address_nobody_confirmed_carries_no_typed_name_of_its_record(): void
    {
        $this->transport();
        $unconfirmed = $this->people->person();
        $board = (new Role)->newQuery()->where('starting_key', StartingRoles::keyOf(StartingRoles::BOARD))->whereNull('retired_at')->firstOrFail();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($unconfirmed, $board, null, ActedBy::system()));
        $name = 'Sample keyholders '.bin2hex(random_bytes(3));
        $role = DB::transaction(fn (): Role => $this->app->make(RoleService::class)->create(new RoleDefinition($name, new AreaLevels(array_fill_keys(array_map(static fn (Area $area): string => $area->value, Area::cases()), Level::None)), [])));

        $this->listen($this->hook(HookName::RoleGranted, ['personId' => $this->people->person()->public_id, 'roleId' => $role->public_id, 'carriesGlobalAdmin' => true]));

        $text = $this->outbox->to($this->emailOf($unconfirmed))[0]->text;
        $this->assertStringNotContainsString($name, $text);
        $this->assertStringContainsString('given the role '.SecurityNotices::TYPED_RECORD.', which makes them', $text);
    }

    #[Group('slow')]
    public function test_a_notice_to_a_role_that_reaches_nobody_at_all_names_the_act_and_each_act_is_its_own_alert(): void
    {
        $admin = $this->knownPerson();
        $entry = $this->entry('board.pluginSettingsChanged');
        $first = $this->hook(HookName::PluginChanged, ['pluginId' => $this->ids->next()->value, 'keysChanged' => true], causedBy: $this->people->person());
        $second = $this->hook(HookName::PluginChanged, ['pluginId' => $this->ids->next()->value, 'keysChanged' => true], causedBy: $this->people->person());

        $this->withOnly($admin, [], function () use ($admin, $entry, $first, $second): void {
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(Suspensions::class)->suspend($admin, 'A sample reason', ActedBy::person($this->people->person())));

            $this->assertSame([], $this->toldOf($entry, $first), 'The one system admin is suspended, and nobody else can be told.');
            $this->assertSame([], $this->toldOf($entry, $second));
        });

        $errors = $this->errors();
        $this->assertCount(2, $errors);
        $this->assertSame('A notice to a role reaches nobody', $errors[0]['message']);
        $this->assertSame('notification board.pluginSettingsChanged of hook '.$first->hookId->value, $errors[0]['context'][AlertHandler::ABOUT]);
        $this->assertSame('notification board.pluginSettingsChanged of hook '.$second->hookId->value, $errors[1]['context'][AlertHandler::ABOUT], 'A second act is a second alert.');
    }

    public function test_the_boards_starting_role_is_never_retired_though_its_holdings_may_all_end(): void
    {
        $board = (new Role)->newQuery()->where('starting_key', StartingRoles::keyOf(StartingRoles::BOARD))->whereNull('retired_at')->firstOrFail();

        $refused = DB::transaction(fn (): true|Refusal => $this->app->make(RoleService::class)->retire($board, ActedBy::system()));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::NoticesGoToRole, $refused->code);
        $this->assertNull($board->refresh()->retired_at);
    }

    public function test_every_notice_to_a_role_goes_to_a_starting_role_that_is_never_retired(): void
    {
        $told = array_map(StartingRoles::keyOf(...), StartingRoles::TOLD);
        foreach ($this->app->make(NotificationCatalogue::class)->all() as $entry) {
            foreach ($entry->startingRoleKeys as $key) {
                $this->assertContains($key, $told, $entry->key);
            }
        }
    }

    public function test_a_board_notice_names_its_record_by_name_with_its_id_beside_it(): void
    {
        $this->transport();
        $boardMember = $this->boardMember();
        $name = 'Sample keyholders '.bin2hex(random_bytes(3));
        $role = DB::transaction(fn (): Role => $this->app->make(RoleService::class)->create(new RoleDefinition($name, new AreaLevels(array_fill_keys(array_map(static fn (Area $area): string => $area->value, Area::cases()), Level::None)), [])));

        $this->listen($this->hook(HookName::RoleGranted, ['personId' => $this->people->person(name: 'Sample New Admin')->public_id, 'roleId' => $role->public_id, 'carriesGlobalAdmin' => true]));

        $this->assertStringContainsString('Sample New Admin was given the role '.$name.' ('.$role->public_id.'), which makes them', $this->outbox->to($this->emailOf($boardMember))[0]->text);
    }

    public function test_a_post_reaches_the_shared_places_set_for_it_and_a_notice_to_people_never_reaches_one(): void
    {
        $posting = $this->transport(['carriesChat', 'toSharedPlace']);
        $entry = new NotificationEntry(
            key: 'test.post'.ucfirst(strtr(bin2hex(random_bytes(6)), '0123456789', 'ghijklmnop')),
            hook: HookName::PersonUpdated,
            receivers: SharedPlacesOfEntry::class,
            audience: Audience::Channel,
            channels: [Channel::ChatChannel],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::short('Something changed at {organization} at {when}.')],
            samples: ['organization' => 'Organization name', 'when' => 'a moment'],
        );
        $this->app->make(NotificationCatalogue::class)->declare($entry);
        $place = 'placeholderChannel'.bin2hex(random_bytes(3));
        $this->assertTrue($this->app->make(NotificationWordings::class)->change($entry, [], [new SharedPlace($posting->id, $place)]));
        $person = $this->people->person();

        $this->listen($this->hook(HookName::PersonUpdated, ['personId' => $person->public_id]));

        $posts = $this->outbox->to($place);
        $this->assertCount(1, $posts);
        $this->assertTrue($posts[0]->to->isPlace());
        $this->assertStringStartsWith('Something changed at ', $posts[0]->text);
        $this->assertSame(1, (new Message)->newQuery()->where('place', $place)->whereNull('person_id')->count(), 'The post is on record, as nobody\'s.');
        $this->assertSame([], $this->messagesOf($person), 'Nothing of the person is sent.');

        $personal = $this->declareNotification();
        $this->expectException(\LogicException::class);
        $this->asJob(function () use ($personal, $posting, $place): void {
            $this->app->make(Notifier::class)->send($personal->key, new NotificationTarget(Recipient::place(new SharedPlace($posting->id, $place)), ['name' => 'x', 'link' => 'y']), $this->ids->next()->value);
        });
    }

    /**
     * Merge two records, as an admin would, and the hook's payload.
     *
     * @param  Person  $kept  The person kept.
     * @param  Person  $merged  The person merged into them.
     * @param  Person  $keepSignInOf  Whose sign-in is kept.
     * @return array<string, string|int|bool|null>
     */
    private function merge(Person $kept, Person $merged, Person $keepSignInOf): array
    {
        $result = DB::transaction(fn (): mixed => $this->app->make(PersonMerger::class)->merge($kept, $merged, $keepSignInOf));
        $this->assertNotInstanceOf(Refusal::class, $result);
        [$hook, $about] = end($this->hooks->announced) ?: [null, []];
        $this->assertSame(HookName::PersonMerged, $hook);

        return $about;
    }

    /**
     * A person whose typed address for messages had its link pressed, so it takes their messages and is
     * told as theirs whether or not they sign in (MEM-21, SEC-14).
     *
     * @param  Person  $person  The person.
     */
    private function confirmed(Person $person): Person
    {
        $this->assertTrue($this->app->make(PersonRecords::class)->confirmEmail($person, $this->emailOf($person)));

        return $person;
    }

    /**
     * The last hook of a name announced, as a listener is handed it.
     *
     * @param  HookName  $name  The hook.
     */
    private function lastHook(HookName $name): HookAnnouncement
    {
        $about = null;
        foreach ($this->hooks->announced as [$hook, $payload]) {
            if ($hook === $name) {
                $about = $payload;
            }
        }
        $this->assertIsArray($about, 'The hook was announced.');

        return $this->hook($name, $about, ['signInAddress']);
    }

    /**
     * A notice to the roles made as one starting key, declared for this test.
     *
     * @param  string  $startingRoleKey  The starting key.
     */
    private function toRole(string $startingRoleKey): NotificationEntry
    {
        $entry = new NotificationEntry(
            key: 'test.toRole'.ucfirst(strtr(bin2hex(random_bytes(6)), '0123456789', 'ghijklmnop')),
            hook: HookName::RoleGranted,
            receivers: RoleHoldersOfEntry::class,
            audience: Audience::Role,
            channels: [Channel::Email],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long('Something', 'Hello {name}. {person} changed at {when}.')],
            samples: ['name' => 'Sample Person', 'person' => 'Another Person', 'when' => 'a moment'],
            startingRoleKeys: [$startingRoleKey],
        );
        $this->app->make(NotificationCatalogue::class)->declare($entry);

        return $entry;
    }

    /**
     * A notice of the catalogue, by its key.
     *
     * @param  string  $key  Its key.
     */
    private function entry(string $key): NotificationEntry
    {
        $entry = $this->app->make(NotificationCatalogue::class)->find($key);
        $this->assertInstanceOf(NotificationEntry::class, $entry);

        return $entry;
    }

    /**
     * The ids of the people a notice to a role tells of a hook.
     *
     * @param  NotificationEntry  $entry  The notice.
     * @param  HookAnnouncement  $hook  The hook.
     * @return list<string>
     */
    private function toldOf(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        return array_map(static fn (NotificationTarget $target): string => (string) $target->recipient->person?->public_id, $this->app->make(RoleHoldersOfEntry::class)->targets($entry, $hook));
    }

    /**
     * The error lines logged.
     *
     * @return list<array{level: string, message: string, context: array<string, mixed>}>
     */
    private function errors(): array
    {
        return array_values(array_filter($this->log->entries(), static fn (array $line): bool => $line['level'] === 'error'));
    }

    /**
     * Do some work while one person alone is a system admin and the people given alone hold the board's
     * role, every other holding of either ended through the roles part, and put everything back after.
     *
     * @param  Person  $admin  The one system admin.
     * @param  list<Person>  $board  The board's holders.
     * @param  \Closure(): void  $work  The work.
     */
    private function withOnly(Person $admin, array $board, \Closure $work): void
    {
        DB::beginTransaction();
        try {
            $grants = $this->app->make(RoleGrantService::class);
            $holdings = $this->app->make(RoleHoldings::class);
            $this->app->make(SystemAdmins::class)->make($admin);
            $boardRole = (new Role)->newQuery()->where('starting_key', StartingRoles::keyOf(StartingRoles::BOARD))->whereNull('retired_at')->firstOrFail();
            foreach ($board as $holder) {
                $this->assertInstanceOf(RoleGrant::class, $grants->give($holder, $boardRole, null, ActedBy::system()));
            }
            $kept = [$admin->id => true];
            $adminRoles = [];
            foreach ($holdings->holders(Permission::SystemGlobalAdmin) as $holding) {
                foreach ($holding->roles as $role) {
                    $adminRoles[$role->id] = true;
                }
            }
            foreach ($holdings->current()->whereIn('role_id', array_keys($adminRoles))->get() as $grant) {
                if (! isset($kept[$grant->person_id])) {
                    $this->assertTrue($grants->end($grant, ActedBy::system()));
                }
            }
            $boardKeys = array_map(static fn (Person $holder): int => $holder->id, $board);
            foreach ($holdings->current()->where('role_id', $boardRole->id)->get() as $grant) {
                if (! in_array($grant->person_id, $boardKeys, true)) {
                    $this->assertTrue($grants->end($grant, ActedBy::system()));
                }
            }
            $this->app->make(HoldingsMemo::class)->forget();
            $work();
        } finally {
            DB::rollBack();
            $this->app->make(HoldingsMemo::class)->forget();
        }
    }

    /**
     * A person whose sign-in address is known, given the board's role.
     */
    private function boardMember(): Person
    {
        $person = $this->knownPerson();
        $board = (new Role)->newQuery()->where('starting_key', StartingRoles::keyOf(StartingRoles::BOARD))->whereNull('retired_at')->firstOrFail();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $board, null, ActedBy::system()));

        return $person;
    }

    /**
     * The messages of the board's notices a person was sent.
     *
     * @param  Person  $person  The person.
     * @return list<Message>
     */
    private function boardMessages(Person $person): array
    {
        return array_values(array_filter($this->messagesOf($person), static fn (Message $message): bool => str_starts_with((string) $message->notification_key, 'board.')));
    }
}
