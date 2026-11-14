<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddresses;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Notifications\NotificationRoles;
use App\Services\Notifications\NotificationWordings;
use App\Services\Notifications\Receivers\RoleHoldersOfEntry;
use App\Services\Notifications\Receivers\SharedPlacesOfEntry;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\SharedPlace;
use App\Support\Notifications\Wording;
use App\Support\People\DetailsChange;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * Who each notice tells (docs/design.md MSG-2, NTF-1, NTF-5, NTF-9, MEM-14, SEC-14, SLK-9, D127): a
 * person's security notice reaches their sign-in address as well as the address their messages go to,
 * which a session can change unconfirmed, and a changed message address is told there; a notice about a
 * key reaches its maker, never whoever caused the hook; a merge tells both sign-in addresses whichever is
 * kept; the board's role is told of a new system admin, a key that reads personal data, a provider's
 * settings changed and personal data sent to a new outside address; and a post
 * reaches the shared places an admin set, while a notice to people never reaches one.
 */
final class NoticeReceiversTest extends NotificationsTestCase
{
    public function test_a_security_notice_reaches_the_sign_in_address_after_the_message_address_was_changed(): void
    {
        $this->transport();
        $person = $this->people->withSignIn();
        $signIn = (string) $this->app->make(SignInAddresses::class)->of($person)?->value;
        $intruders = 'elsewhere-'.bin2hex(random_bytes(4)).'@example.org';
        DB::transaction(fn (): Person => $this->app->make(PersonRecords::class)->changeDetails($person, new DetailsChange(changesEmail: true, email: $intruders)));

        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));

        $this->assertCount(1, $this->outbox->to($intruders));
        $this->assertCount(1, $this->outbox->to($signIn), 'The sign-in address hears of it as well.');
        $this->assertStringContainsString('Hello '.$person->name.'.', $this->outbox->to($signIn)[0]->text, 'The sign-in address is the person\'s, so it carries their name.');
        $this->assertStringContainsString('Hello there.', $this->outbox->to($intruders)[0]->text, 'An address nobody confirmed carries nothing a person typed.');
    }

    public function test_a_changed_message_address_is_told_to_the_sign_in_address_and_another_change_tells_nobody(): void
    {
        $this->transport();
        $person = $this->people->withSignIn();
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
        $kept = $this->people->withSignIn();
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
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($boardMember, $board, null, null));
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
        $this->assertInstanceOf(Role::class, $roles->change($board, 'Trustees '.$this->ids->next()->value, null, null, null));
        try {
            $this->listen($this->hook(HookName::RoleGranted, ['personId' => $this->people->person()->public_id, 'carriesGlobalAdmin' => true]));
        } finally {
            $this->assertInstanceOf(Role::class, $roles->change($board->refresh(), $name, null, null, null));
        }

        $this->assertSame(['board.systemAdminMade'], array_map(static fn (Message $message): ?string => $message->notification_key, $this->boardMessages($boardMember)), 'The board is found by its key, not its name.');
        $this->assertFalse($this->log->has('error', 'A notice to a role finds no role in use'));
    }

    public function test_a_notice_to_a_role_that_finds_no_role_in_use_logs_an_error(): void
    {
        $entry = new NotificationEntry(
            key: 'sample.toNoRole',
            hook: HookName::RoleGranted,
            receivers: RoleHoldersOfEntry::class,
            audience: Audience::Role,
            channels: [Channel::Email],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [new Wording(Channel::Email, 'A sample', 'A sample.')],
            samples: [],
            startingRoleKeys: ['noSuchStartingRole'],
        );

        $holders = $this->app->make(NotificationRoles::class)->holdersOf($entry);

        $this->assertSame([], $holders);
        $this->assertTrue($this->log->has('error', 'A notice to a role finds no role in use'));
    }

    public function test_the_board_is_told_when_a_key_that_reads_personal_data_is_made(): void
    {
        $this->transport();
        $boardMember = $this->knownPerson();
        $board = (new Role)->newQuery()->where('starting_key', StartingRoles::keyOf(StartingRoles::BOARD))->whereNull('retired_at')->firstOrFail();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($boardMember, $board, null, null));
        $maker = $this->people->person();

        $this->listen($this->hook(HookName::IntegrationKeyCreated, ['integrationKeyId' => $this->ids->next()->value, 'madeByPersonId' => $maker->public_id, 'readsPersonalData' => false]));
        $this->assertSame([], $this->boardMessages($boardMember));
        $this->listen($this->hook(HookName::IntegrationKeyCreated, ['integrationKeyId' => $this->ids->next()->value, 'madeByPersonId' => $maker->public_id, 'readsPersonalData' => true]));

        $this->assertSame(['board.personalDataKeyMade'], array_map(static fn (Message $message): ?string => $message->notification_key, $this->boardMessages($boardMember)));
    }

    public function test_the_board_is_told_who_changed_a_providers_keys_and_of_no_other_change(): void
    {
        $this->transport();
        $boardMember = $this->boardMember();
        $changer = $this->people->person(name: 'Sample Provider Admin');

        $this->listen($this->hook(HookName::ProviderChanged, ['providerId' => $this->ids->next()->value, 'keysChanged' => false], causedBy: $changer));
        $this->assertSame([], $this->boardMessages($boardMember), 'A change that leaves the keys alone is not told.');
        $this->listen($this->hook(HookName::ProviderChanged, ['providerId' => $this->ids->next()->value, 'keysChanged' => true], causedBy: $changer));
        $this->travelTo(now()->addMinutes(2));
        $this->listen($this->hook(HookName::ProviderChanged, ['providerId' => $this->ids->next()->value, 'keysChanged' => true]));

        $this->assertSame(['board.providerSettingsChanged', 'board.providerSettingsChanged'], array_map(static fn (Message $message): ?string => $message->notification_key, $this->boardMessages($boardMember)));
        $texts = array_map(static fn (object $message): string => $message->text, $this->outbox->to($this->emailOf($boardMember)));
        $this->assertStringContainsString('Sample Provider Admin changed the keys of the provider ', $texts[0]);
        $this->assertStringContainsString(RoleHoldersOfEntry::NOBODY_NAMED.' changed the keys of the provider ', $texts[1], 'A change no person made still names a doer.');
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
        $changer = $this->people->person(name: 'Sample Provider Admin');
        $first = $this->ids->next()->value;
        $second = $this->ids->next()->value;

        $this->listen($this->hook(HookName::ProviderChanged, ['providerId' => $first, 'keysChanged' => true], causedBy: $changer));
        $this->listen($this->hook(HookName::ProviderChanged, ['providerId' => $second, 'keysChanged' => true], causedBy: $changer));

        $this->assertCount(2, $this->boardMessages($boardMember), 'Two providers changed in one minute by one person are two notices.');
        $texts = array_map(static fn (object $message): string => $message->text, $this->outbox->to($this->emailOf($boardMember)));
        $this->assertStringContainsString('the provider '.$first.' of', $texts[0]);
        $this->assertStringContainsString('the provider '.$second.' of', $texts[1]);
    }

    public function test_the_board_is_found_by_the_key_its_role_keeps_and_never_by_a_name(): void
    {
        $this->transport();
        $boardMember = $this->boardMember();
        $board = (new Role)->newQuery()->where('starting_key', StartingRoles::keyOf(StartingRoles::BOARD))->whereNull('retired_at')->firstOrFail();
        $roles = $this->app->make(RoleService::class);
        $impostor = $this->knownPerson();
        $named = $roles->create(new RoleDefinition(StartingRoles::BOARD, new AreaLevels(array_fill_keys(array_map(static fn (Area $area): string => $area->value, Area::cases()), Level::None)), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($impostor, $named, null, null));
        $this->assertInstanceOf(Role::class, DB::transaction(static fn (): mixed => $roles->change($board, 'Renamed board '.bin2hex(random_bytes(3)), null, null, null)));
        try {
            $this->listen($this->hook(HookName::ProviderChanged, ['providerId' => $this->ids->next()->value, 'keysChanged' => true], causedBy: $this->people->person()));
        } finally {
            DB::transaction(static fn (): mixed => $roles->change($board, StartingRoles::BOARD, null, null, null));
            DB::transaction(static fn (): mixed => $roles->retire($named, null));
        }

        $this->assertCount(1, $this->boardMessages($boardMember), 'The board renamed is still told.');
        $this->assertSame([], $this->boardMessages($impostor), 'A role an admin made under the board\'s name is not the board.');
    }

    public function test_a_notice_to_a_role_that_reaches_nobody_but_who_caused_it_logs_an_error(): void
    {
        $this->transport();
        $entry = new NotificationEntry(
            key: 'test.toRole'.ucfirst(strtr(bin2hex(random_bytes(6)), '0123456789', 'ghijklmnop')),
            hook: HookName::PersonUpdated,
            receivers: RoleHoldersOfEntry::class,
            audience: Audience::Role,
            channels: [Channel::Email],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [new Wording(Channel::Email, 'Something', 'Hello {name}. {person} changed at {when}.')],
            samples: ['name' => 'Sample Person', 'person' => 'Another Person', 'when' => 'a moment'],
            startingRoleKeys: ['aRoleTheSystemNeverStartedWith'],
        );
        $this->app->make(NotificationCatalogue::class)->declare($entry);

        $this->listen($this->hook(HookName::PersonUpdated, ['personId' => $this->people->person()->public_id]));

        $errors = array_values(array_filter($this->log->entries(), static fn (array $line): bool => $line['level'] === 'error' && $line['message'] === 'A notice to a role reaches nobody but the person who caused it'));
        $this->assertCount(1, $errors);
        $this->assertSame($entry->key, $errors[0]['context']['notificationKey']);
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
            defaults: [new Wording(Channel::ChatChannel, null, 'Something changed at {organization} at {when}.')],
            samples: ['organization' => 'Organization name', 'when' => 'a moment'],
        );
        $this->app->make(NotificationCatalogue::class)->declare($entry);
        $place = 'placeholderChannel'.bin2hex(random_bytes(3));
        $this->assertTrue($this->app->make(NotificationWordings::class)->change($entry, null, [new SharedPlace($posting->id, $place)]));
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
     * A person whose sign-in address is known, given the board's role.
     */
    private function boardMember(): Person
    {
        $person = $this->knownPerson();
        $board = (new Role)->newQuery()->where('starting_key', StartingRoles::keyOf(StartingRoles::BOARD))->whereNull('retired_at')->firstOrFail();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $board, null, null));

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
