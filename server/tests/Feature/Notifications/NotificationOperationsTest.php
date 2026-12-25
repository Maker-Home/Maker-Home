<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Enums\People\SuppressionReason;
use App\Models\Notifications\Message;
use App\Models\Permissions\Role;
use App\Services\Notifications\Receivers\EntryDestinations;
use App\Services\Notifications\Receivers\RoleHoldersOfEntry;
use App\Services\Notifications\SuppressionListService;
use App\Services\Tasks\TaskListSummaries;
use App\Support\Api\Caller;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationSettings;
use App\Support\Notifications\Wording;
use App\Support\Permissions\StartingRoles;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\Database\CountsStatements;

/**
 * The operations on the catalogue of notifications: listing and reading it with its long and its short version,
 * changing either and the destinations, previewing a version, and an admin's test send (NTF-1, SLK-5, SLK-9).
 */
final class NotificationOperationsTest extends NotificationsTestCase
{
    use CountsStatements;

    /** The fields of a notification, in their order. */
    private const array FIELDS = ['key', 'etag', 'hook', 'audience', 'group', 'roleIds', 'channels', 'canBeTurnedOff', 'timing', 'longVersion', 'shortVersion', 'destinations', 'enabled'];

    public function test_the_catalogue_is_listed_in_key_order_and_paged(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesNotificationView]);

        $first = $this->callOperation('GET', '/api/v1/notifications?limit=2', headers: $as);

        $first->assertStatus(200);
        $this->assertSame('no-store', $first->headers->get('Cache-Control'));
        $this->assertSame(['affiliation.expiring', 'agreements.signAgainDue'], array_column((array) $first->json('items'), 'key'));
        $this->assertSame(self::FIELDS, array_keys((array) $first->json('items.0')));
        $next = $this->callOperation('GET', '/api/v1/notifications?limit=2&cursor='.$first->json('nextCursor'), headers: $as);
        $this->assertSame(['agreements.signAgainDueGuardian', 'agreements.signAgainDueMinor'], array_column((array) $next->json('items'), 'key'));
        $all = $this->callOperation('GET', '/api/v1/notifications?limit=200', headers: $as);
        $this->assertCount(count($this->app->make(NotificationCatalogue::class)->all()), (array) $all->json('items'), 'Every notification every part declares is listed.');
        $this->assertNull($all->json('nextCursor'));
        $this->callOperation('GET', '/api/v1/notifications?cursor=madeUp', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
        $this->callOperation('GET', '/api/v1/notifications?audience=person', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['audience']]]);
    }

    public function test_a_page_of_four_notifications_to_roles_costs_the_statements_of_one(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesNotificationView]);
        $stem = 'test.counted'.ucfirst(strtr(bin2hex(random_bytes(6)), '0123456789', 'ghijklmnop'));
        foreach (['A' => StartingRoles::BOARD, 'B' => StartingRoles::MEMBERSHIP, 'C' => StartingRoles::EVENTS, 'D' => StartingRoles::TREASURER] as $letter => $role) {
            $this->app->make(NotificationCatalogue::class)->declare(new NotificationEntry(
                key: $stem.$letter,
                hook: HookName::RoleGranted,
                receivers: RoleHoldersOfEntry::class,
                audience: Audience::Role,
                group: NotificationGroup::Security,
                channels: [Channel::Email],
                canBeTurnedOff: false,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [Wording::long('Something', 'Hello {name}.')],
                samples: ['name' => 'Sample Person'],
                startingRoleKeys: [(string) StartingRoles::keyOf($role)],
            ));
        }
        // The list is in key order, so the page starts at the test's first and holds its four alone.
        $path = $this->pageFrom('/api/v1/notifications?', $stem.'A', $as, 'key');
        $page = fn (int $limit): \Closure => fn (): mixed => $this->callOperation('GET', $path.'limit='.$limit, headers: $as)->assertStatus(200);
        $page(1)()->assertJsonPath('items.0.key', $stem.'A');
        $one = $this->statementCount($page(1));

        $items = (array) $page(4)()->json('items');
        $this->assertSame([$stem.'A', $stem.'B', $stem.'C', $stem.'D'], array_column($items, 'key'));
        $this->assertCount(4, array_unique(array_map(static fn (array $item): string => (string) json_encode($item['roleIds']), $items)), 'Each tells roles of its own.');
        $this->assertSame($one, $this->statementCount($page(4)));
    }

    public function test_a_notification_is_read_with_what_its_part_declares_and_an_unknown_key_is_not_found(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesNotificationView]);
        $this->askTheDoubleForAuthorization();

        $response = $this->callOperation('GET', '/api/v1/notifications/security.signInAddressChanged', headers: $as);

        $response->assertStatus(200)->assertJsonPath('hook', 'signInAddress.changed')->assertJsonPath('audience', 'person')
            ->assertJsonPath('channels', ['email', 'chatDirectMessage'])->assertJsonPath('canBeTurnedOff', false)->assertJsonPath('timing', 'atOnce')
            ->assertJsonPath('longVersion.subject', 'Your sign-in address was changed')->assertJsonPath('longVersion.channels', ['email'])
            ->assertJsonPath('shortVersion.channels', ['chatDirectMessage'])->assertJsonPath('destinations', [])->assertJsonPath('roleIds', []);
        $this->assertSame(['body', 'channels'], array_keys((array) $response->json('shortVersion')), 'The short version has no subject.');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $board = (new Role)->newQuery()->where('starting_key', StartingRoles::keyOf(StartingRoles::BOARD))->whereNull('retired_at')->orderBy('id')->pluck('public_id')->all();
        $this->callOperation('GET', '/api/v1/notifications/board.systemAdminMade', headers: $as)->assertStatus(200)
            ->assertJsonPath('audience', 'role')->assertJsonPath('roleIds', $board);
        $this->assertNotSame([], $board, 'The board\'s starting role is the one told.');
        $this->callOperation('GET', '/api/v1/notifications/security.noSuchNotice', headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/notifications/Not-A-Key', headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_a_notice_by_email_alone_answers_no_short_version_and_one_posted_to_a_shared_place_no_long_one(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesNotificationView]);

        $emailOnly = $this->callOperation('GET', '/api/v1/notifications/'.SignInPagesNotices::SIGN_IN_LINK, headers: $as);
        $posted = $this->callOperation('GET', '/api/v1/notifications/'.TaskListSummaries::NEW_ITEM_KEY, headers: $as);

        $emailOnly->assertStatus(200)->assertJsonPath('channels', ['email'])->assertJsonPath('longVersion.channels', ['email']);
        $this->assertArrayNotHasKey('shortVersion', (array) $emailOnly->json());
        $posted->assertStatus(200)->assertJsonPath('channels', ['chatChannel'])->assertJsonPath('shortVersion.channels', ['chatChannel'])
            ->assertJsonPath('shortVersion.body', '{taskListName}: a new task is waiting. {link}');
        $this->assertArrayNotHasKey('longVersion', (array) $posted->json());
        $this->assertRespondsAsDeclared($emailOnly);
        $this->assertRespondsAsDeclared($posted);
    }

    public function test_an_admin_changes_the_long_version_with_a_reauthentication_and_email_is_sent_so(): void
    {
        $this->transport();
        [$admin, $as] = $this->signedIn([Permission::MessagesNotificationEdit, Permission::MessagesNotificationView]);
        $long = ['subject' => 'Password changed for {name}', 'body' => 'Dear {name}, your password changed at {when}.'];
        $shortBefore = $this->callOperation('GET', '/api/v1/notifications/security.passwordChanged', headers: $as)->json('shortVersion');

        $response = $this->callOperation('PATCH', '/api/v1/notifications/security.passwordChanged', ['longVersion' => $long], $this->withTagOf('/api/v1/notifications/security.passwordChanged', $as));

        $response->assertStatus(200)->assertJsonPath('longVersion', [...$long, 'channels' => ['email']])->assertJsonPath('shortVersion', $shortBefore);
        $this->assertRespondsAsDeclared($response);
        $this->assertSame([['fresh' => 'recent', 'operation' => 'changeNotification']], ApiTestCase::withoutTags(array_map(static fn (array $asked): array => ['fresh' => $asked[0]->value, 'operation' => $asked[1]], $this->reauthentications->asked)));
        $entry = DB::table('audit_entries')->where('record_type', 'notificationWording')->orderByDesc('id')->first();
        $this->assertNotNull($entry);
        $this->assertSame([$admin->public_id, 'changeNotification'], [$entry->actor_person_id, $entry->operation_id]);
        // The run's tests share one database, and another may have left this notification's short version changed: only the long one is this test's.
        $this->assertContains('long', DB::table('notification_wordings')->where('notification_key', 'security.passwordChanged')->pluck('version')->all());
        $this->callOperation('GET', '/api/v1/notifications/security.passwordChanged', headers: $as)->assertJsonPath('longVersion.subject', $long['subject']);

        $person = $this->knownPerson('Sample Member Two');
        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));
        $this->assertSame('Password changed for Sample Member Two', $this->outbox->to($this->emailOf($person))[0]->subject);

        $this->callOperation('PATCH', '/api/v1/notifications/security.passwordChanged', ['longVersion' => ['subject' => 'Your password was changed', 'body' => 'Hello {name}. The password of your {organization} account was changed at {when}. If you did not change it, tell an admin immediately.']], $this->withTagOf('/api/v1/notifications/security.passwordChanged', $as))->assertStatus(200);
        $this->assertSame(0, DB::table('notification_wordings')->where('notification_key', 'security.passwordChanged')->count(), 'Wording set back to the default leaves no row.');
    }

    public function test_the_short_version_is_what_a_direct_message_carries_and_both_versions_change_in_one_call(): void
    {
        $chat = $this->transport(['carriesChat']);
        [, $as] = $this->signedIn([Permission::MessagesNotificationEdit]);
        $person = $this->knownPerson('Sample Member Three');
        $this->tieChat($person, $chat);
        DB::transaction(fn (): bool => $this->app->make(SuppressionListService::class)->add($this->emailOf($person), SuppressionReason::Bounced, null));

        $default = 'Hello {name}. The password of your {organization} account was changed at {when}. If you did not change it, tell an admin immediately.';

        $changed = $this->callOperation('PATCH', '/api/v1/notifications/security.passwordChanged', [
            'longVersion' => ['subject' => 'Your password changed', 'body' => 'Dear {name}, your password changed at {when}.'],
            'shortVersion' => ['body' => 'The password of {name} changed at {when}.'],
        ], $this->withTagOf('/api/v1/notifications/security.passwordChanged', $as));
        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));

        $changed->assertStatus(200)->assertJsonPath('shortVersion.body', 'The password of {name} changed at {when}.')->assertJsonPath('longVersion.subject', 'Your password changed');
        $this->assertSame(['long', 'short'], DB::table('notification_wordings')->where('notification_key', 'security.passwordChanged')->orderBy('version')->pluck('version')->all());
        $this->assertCount(1, $this->outbox->carried, 'The person is reached by chat alone.');
        $this->assertNull($this->outbox->carried[0]['message']->subject, 'A chat message has no subject.');
        $this->assertStringStartsWith('The password of Sample Member Three changed at ', $this->outbox->carried[0]['message']->text);
        $this->callOperation('PATCH', '/api/v1/notifications/security.passwordChanged', [
            'longVersion' => ['subject' => 'Your password was changed', 'body' => $default],
            'shortVersion' => ['body' => $default],
        ], $this->withTagOf('/api/v1/notifications/security.passwordChanged', $as))->assertStatus(200);
        $this->assertSame(0, DB::table('notification_wordings')->where('notification_key', 'security.passwordChanged')->count(), 'Both versions set back to the default leave no row.');
    }

    public function test_a_change_the_notification_cannot_take_is_refused_and_writes_nothing(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesNotificationEdit]);
        $path = '/api/v1/notifications/security.roleGiven';

        $this->callOperation('PATCH', $path, [], $as)->assertStatus(400);
        $this->callOperation('PATCH', $path, ['longVersion' => ['subject' => 'S', 'body' => 'Hello {nickname}.']], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['longVersion.body']]]);
        $this->callOperation('PATCH', $path, ['longVersion' => ['body' => 'No subject field.']], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['longVersion.subject']]]);
        $this->callOperation('PATCH', $path, ['longVersion' => ['subject' => '  ', 'body' => 'Hi.']], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['longVersion.subject']]]);
        $this->callOperation('PATCH', $path, ['shortVersion' => ['subject' => 'A subject', 'body' => 'Hi.']], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['shortVersion.subject']]]);
        $inSubject = $this->callOperation('PATCH', $path, ['longVersion' => ['subject' => 'Hi {nickname}', 'body' => 'Hello.']], $as);
        $inSubject->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['longVersion.subject']]]);
        $this->assertArrayNotHasKey('longVersion.body', (array) $inSubject->json('error.fields'), 'A value named in the subject is the subject\'s fault.');
        $secret = $this->declareNotification(secretParameters: ['link']);
        $both = $this->callOperation('PATCH', '/api/v1/notifications/'.$secret->key, ['longVersion' => ['subject' => 'Open {link}', 'body' => 'Hello {nickname}.']], $this->withTagOf('/api/v1/notifications/'.$secret->key, $as));
        $both->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['longVersion.subject', 'longVersion.body']]]);
        $this->assertStringContainsString('nickname', (string) $both->json('error.fields')['longVersion.body'], 'Every fault of the wording is answered at once.');
        $this->assertStringContainsString('secret', (string) $both->json('error.fields')['longVersion.subject']);
        $this->callOperation('PATCH', $path, ['longVersion' => ['subject' => 'S', 'body' => 'Hi.', 'html' => '<b>Hi</b>']], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['longVersion.html']]]);
        $byChannel = $this->callOperation('PATCH', $path, ['wording' => [['channel' => 'email', 'subject' => 'S', 'body' => 'Hi.']]], $as);
        $byChannel->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertNotSame([], array_filter(array_keys((array) $byChannel->json('error.fields')), static fn (string $field): bool => str_starts_with($field, 'wording')), 'A wording by channel is a field the operation does not declare.');
        $this->callOperation('PATCH', $path, ['destinations' => [['pluginId' => $this->transport(['carriesChat'])->id->value, 'destination' => 'placeholderChannel']]], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['destinations']]]);
        $this->callOperation('PATCH', '/api/v1/notifications/'.SignInPagesNotices::SIGN_IN_LINK, ['shortVersion' => ['body' => 'Your link: {link}']], $this->withTagOf('/api/v1/notifications/'.SignInPagesNotices::SIGN_IN_LINK, $as))
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['shortVersion']]]);
        $this->callOperation('PATCH', '/api/v1/notifications/'.TaskListSummaries::NEW_ITEM_KEY, ['longVersion' => ['subject' => 'New', 'body' => '{taskListName} {link}']], $this->withTagOf('/api/v1/notifications/'.TaskListSummaries::NEW_ITEM_KEY, $as))
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['longVersion']]]);
        $this->assertSame(0, DB::table('notification_wordings')->whereIn('notification_key', ['security.roleGiven', $secret->key, SignInPagesNotices::SIGN_IN_LINK, TaskListSummaries::NEW_ITEM_KEY])->count());
    }

    public function test_a_board_notice_reworded_without_a_value_its_default_names_is_refused_in_either_version_and_one_that_keeps_them_is_taken(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesNotificationEdit]);
        $path = '/api/v1/notifications/board.systemAdminMade';

        foreach (['Hello {name}.', 'Hello {name}. {person} was made a system admin of {organization}.'] as $saysNothing) {
            $refused = $this->callOperation('PATCH', $path, ['shortVersion' => ['body' => $saysNothing]], $as);
            $refused->assertStatus(422)->assertJsonPath('error.code', 'wordingDropsParameter')->assertJsonStructure(['error' => ['fields' => ['shortVersion.body']]]);
            $this->assertRespondsAsDeclared($refused);
        }
        $default = 'Hello {name}. {person} was given the role {record}, which makes them a system admin of {organization}, at {when}.';
        $long = $this->callOperation('PATCH', $path, ['longVersion' => ['subject' => 'A system admin was made', 'body' => 'Hello {name}.'], 'shortVersion' => ['body' => $default]], $as);
        $long->assertStatus(422)->assertJsonPath('error.code', 'wordingDropsParameter')->assertJsonStructure(['error' => ['fields' => ['longVersion.body']]]);
        $this->assertArrayNotHasKey('shortVersion.body', (array) $long->json('error.fields'), 'The short version kept every value.');
        $this->assertSame(0, DB::table('notification_wordings')->where('notification_key', 'board.systemAdminMade')->count());
        $kept = 'At {when}, {person} was given {record}, and is now a system admin of {organization}. Hello {name}.';
        $this->callOperation('PATCH', $path, ['shortVersion' => ['body' => $kept]], $as)->assertStatus(200);
        $this->assertSame(1, DB::table('notification_wordings')->where('notification_key', 'board.systemAdminMade')->count());

        $this->callOperation('PATCH', $path, ['shortVersion' => ['body' => $default]], $as)->assertStatus(200);
        $this->callOperation('PATCH', '/api/v1/notifications/security.roleEnded', ['shortVersion' => ['body' => 'A role ended.']], $this->withTagOf('/api/v1/notifications/security.roleEnded', $as))->assertStatus(200);
        $this->callOperation('PATCH', '/api/v1/notifications/security.roleEnded', ['shortVersion' => ['body' => 'Hello {name}. A role you had in {organization} ended at {when}.']], $this->withTagOf('/api/v1/notifications/security.roleEnded', $as))->assertStatus(200);
        $this->assertSame(0, DB::table('notification_wordings')->whereIn('notification_key', ['board.systemAdminMade', 'security.roleEnded'])->count(), 'A notice the person it is about receives may say less.');
    }

    public function test_a_notification_to_a_shared_place_takes_places_at_a_transport_that_posts_to_one(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesNotificationEdit]);
        $entry = $this->declareNotification(audience: Audience::Channel);
        $posting = $this->transport(['carriesChat', 'postsToDestinations']);
        $directOnly = $this->transport(['carriesChat']);
        $path = '/api/v1/notifications/'.$entry->key;

        $this->callOperation('PATCH', $path, ['destinations' => [['pluginId' => $directOnly->id->value, 'destination' => 'placeholderChannel']]], $this->withTagOf($path, $as))
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['destinations.0.pluginId']]]);
        $this->callOperation('PATCH', $path, ['destinations' => [['pluginId' => $this->transport(['carriesChat'])->id->value, 'destination' => 'placeholderChannel']]], $this->withTagOf($path, $as))
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $changed = $this->callOperation('PATCH', $path, ['destinations' => [['pluginId' => $posting->id->value, 'destination' => 'placeholderChannel'], ['pluginId' => $posting->id->value, 'destination' => 'otherPlaceholderChannel']]], $this->withTagOf($path, $as));
        $changed->assertStatus(200)->assertJsonPath('destinations', [['pluginId' => $posting->id->value, 'destination' => 'placeholderChannel'], ['pluginId' => $posting->id->value, 'destination' => 'otherPlaceholderChannel']]);
        $this->callOperation('PATCH', $path, ['destinations' => [['pluginId' => $posting->id->value, 'destination' => 'otherPlaceholderChannel']]], $this->withTagOf($path, $as))
            ->assertStatus(200)->assertJsonPath('destinations', [['pluginId' => $posting->id->value, 'destination' => 'otherPlaceholderChannel']]);
    }

    public function test_a_preview_fills_the_saved_or_the_unsaved_version_with_made_up_values_and_stores_nothing(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesNotificationEdit]);
        $path = '/api/v1/notifications/security.newDevice/preview';
        $before = [DB::table('messages')->count(), DB::table('audit_entries')->count()];

        $saved = $this->callOperation('POST', $path, ['version' => 'long'], $as);
        $unsaved = $this->callOperation('POST', $path, ['version' => 'short', 'shortVersion' => ['body' => 'Hi {name} <there>']], $as);

        $saved->assertStatus(200)->assertJsonPath('version', 'long')->assertJsonPath('subject', 'A new device signed in to your account');
        $this->assertSame('no-store', $saved->headers->get('Cache-Control'));
        $this->assertRespondsAsDeclared($saved);
        $this->assertStringContainsString('Hello Sample Person.', (string) $saved->json('body'));
        $unsaved->assertStatus(200)->assertJsonPath('version', 'short')->assertJsonPath('body', 'Hi Sample Person <there>');
        $this->assertArrayNotHasKey('subject', (array) $unsaved->json(), 'The short version has no subject.');
        $this->assertRespondsAsDeclared($unsaved);
        $this->assertSame($before, [DB::table('messages')->count(), DB::table('audit_entries')->count()], 'Nothing is sent and nothing is stored.');
        $this->assertSame([], $this->outbox->carried);
        $this->callOperation('POST', '/api/v1/notifications/'.SignInPagesNotices::SIGN_IN_LINK.'/preview', ['version' => 'short'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['version']]]);
        $this->callOperation('POST', $path, ['version' => 'chatDirectMessage'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['version']]]);
        $this->callOperation('POST', $path, ['version' => 'long', 'shortVersion' => ['body' => 'x']], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['shortVersion']]]);
        $this->callOperation('POST', $path, ['version' => 'long', 'longVersion' => ['subject' => 'S', 'body' => '{secretThing}']], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['longVersion.body']]]);
        $this->callOperation('POST', $path, ['version' => 'short', 'shortVersion' => ['subject' => 'Hi', 'body' => 'x']], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['shortVersion.subject']]]);
        $this->callOperation('POST', $path, ['version' => 'long', 'send' => true], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['send']]]);
    }

    public function test_a_preview_refuses_board_wording_that_saving_would_refuse(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesNotificationEdit]);
        $path = '/api/v1/notifications/board.systemAdminMade';
        $saysNothing = ['shortVersion' => ['body' => 'Hello {name}.']];

        $previewed = $this->callOperation('POST', $path.'/preview', ['version' => 'short', ...$saysNothing], $as);
        $saved = $this->callOperation('PATCH', $path, $saysNothing, $as);

        $previewed->assertStatus(422)->assertJsonPath('error.code', 'wordingDropsParameter')->assertJsonStructure(['error' => ['fields' => ['shortVersion.body']]]);
        $this->assertRespondsAsDeclared($previewed);
        $this->assertSame($saved->json('error'), $previewed->json('error'), 'The preview and the save judge the wording alike.');
        $kept = 'At {when}, {person} was given {record}, and is now a system admin of {organization}. Hello {name}.';
        $this->callOperation('POST', $path.'/preview', ['version' => 'short', 'shortVersion' => ['body' => $kept]], $as)->assertStatus(200);
    }

    public function test_a_test_send_goes_to_the_admin_alone_once_for_each_idempotency_key(): void
    {
        $this->transport();
        [$admin, $as] = $this->signedIn([Permission::MessagesNotificationEdit]);
        $headers = [...$as, 'Idempotency-Key' => 'test-send-'.bin2hex(random_bytes(8))];
        $path = '/api/v1/notifications/security.roleGiven/sendTest';

        $first = $this->callOperation('POST', $path, ['version' => 'long'], $headers);
        $repeat = $this->callOperation('POST', $path, ['version' => 'long'], $headers);

        $first->assertStatus(202);
        $repeat->assertStatus(202);
        $this->assertSame('', (string) $first->getContent());
        $this->assertSame('no-store', $first->headers->get('Cache-Control'));
        $this->assertCount(1, $this->outbox->carried, 'A repeat with the same key sends nothing.');
        $this->assertCount(1, $this->outbox->to($this->emailOf($admin)));
        $this->assertStringContainsString('Hello Sample Person.', $this->outbox->carried[0]['message']->text, 'It is filled with the made-up values.');
        $this->assertSame([['email', 'sent']], $this->channelStates($admin), 'It is on the admin\'s own record.');
        $this->assertTrue($this->messagesOf($admin)[0]->test, 'It is recorded as a test.');
        $this->callOperation('POST', $path, ['version' => 'long'], [...$as, 'Idempotency-Key' => 'another-send-'.bin2hex(random_bytes(8))])->assertStatus(202);
        $this->assertCount(2, $this->outbox->carried);
    }

    public function test_a_key_alone_sends_a_test_to_the_person_it_names_and_a_person_may_name_another(): void
    {
        $this->freezeTime();
        $this->transport();
        [$admin, $as] = $this->signedIn([Permission::MessagesNotificationEdit]);
        $other = $this->people->withSignIn();
        $this->assertTrue($this->app->make(PersonRepository::class)->confirmEmail($other, $this->emailOf($other)), 'A separate address takes messages once its link is pressed (MEM-21).');
        $keyId = $this->ids->next();
        $this->callers->accept('key-'.$keyId->value, new Caller(CredentialType::IntegrationKey, integrationKeyId: $keyId));
        $this->permissions->grant($keyId, Permission::MessagesNotificationEdit);
        $this->permissions->authorize($keyId, $admin->public_id);
        $key = ['Authorization' => 'Bearer key-'.$keyId->value];
        $path = '/api/v1/notifications/security.roleGiven/sendTest';

        $this->callOperation('POST', $path, ['version' => 'long'], [...$key, 'Idempotency-Key' => 'key-'.bin2hex(random_bytes(8))])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
            ->assertJsonPath('error.message', 'Name the person the test goes to.');
        $this->callOperation('POST', $path, ['version' => 'long', 'toPersonId' => $other->public_id], [...$key, 'Idempotency-Key' => 'key-'.bin2hex(random_bytes(8))])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', $path, ['version' => 'long', 'toPersonId' => $admin->public_id], [...$key, 'Idempotency-Key' => 'key-'.bin2hex(random_bytes(8))])->assertStatus(202);
        $this->permissions->authorize($admin->publicId(), $other->public_id);
        $this->callOperation('POST', $path, ['version' => 'long', 'toPersonId' => $other->public_id], [...$as, 'Idempotency-Key' => 'other-'.bin2hex(random_bytes(8))])->assertStatus(202);

        $this->assertCount(1, $this->outbox->to($this->emailOf($admin)), 'The key\'s test went to the person it named.');
        $this->assertCount(1, $this->outbox->to($this->emailOf($other)), 'The admin\'s went to the person they named.');
        $this->assertTrue($this->messagesOf($other)[0]->test);
    }

    public function test_a_test_of_the_short_version_goes_by_direct_message(): void
    {
        $chat = $this->transport(['carriesChat']);
        [$admin, $as] = $this->signedIn([Permission::MessagesNotificationEdit]);
        $this->tieChat($admin, $chat);

        $this->callOperation('POST', '/api/v1/notifications/security.roleGiven/sendTest', ['version' => 'short'], [...$as, 'Idempotency-Key' => 'short-send-'.bin2hex(random_bytes(8))])->assertStatus(202);

        $this->assertCount(1, $this->outbox->carried);
        $this->assertNull($this->outbox->carried[0]['message']->subject);
        $this->assertSame([['chatDirectMessage', 'sent']], $this->channelStates($admin));
        $this->assertTrue($this->messagesOf($admin)[0]->test);
    }

    public function test_a_test_of_a_post_to_a_shared_place_goes_to_the_admin_alone_by_direct_message(): void
    {
        $chat = $this->transport(['carriesChat', 'postsToDestinations']);
        [$admin, $as] = $this->signedIn([Permission::MessagesNotificationEdit]);
        $this->tieChat($admin, $chat);

        $this->callOperation('POST', '/api/v1/notifications/'.TaskListSummaries::NEW_ITEM_KEY.'/sendTest', ['version' => 'short'], [...$as, 'Idempotency-Key' => 'post-test-'.bin2hex(random_bytes(8))])->assertStatus(202);

        $this->assertCount(1, $this->outbox->carried, 'Nothing is posted to a destination.');
        $this->assertFalse($this->outbox->carried[0]['message']->to->isDestination());
        $this->assertNull($this->outbox->carried[0]['message']->subject);
        $this->assertStringStartsWith('Sample list: a new task is waiting. ', $this->outbox->carried[0]['message']->text);
        $this->assertSame([['chatDirectMessage', 'sent']], $this->channelStates($admin));
        $this->assertTrue($this->messagesOf($admin)[0]->test);
    }

    public function test_a_post_to_a_shared_place_carries_the_short_version_an_admin_saved(): void
    {
        $posting = $this->transport(['carriesChat', 'postsToDestinations']);
        [, $as] = $this->signedIn([Permission::MessagesNotificationEdit]);
        $entry = new NotificationEntry(
            key: 'test.post'.ucfirst(strtr(bin2hex(random_bytes(6)), '0123456789', 'ghijklmnop')),
            hook: HookName::PersonUpdated,
            receivers: EntryDestinations::class,
            audience: Audience::Channel,
            channels: [Channel::ChatChannel],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::short('Something changed at {organization} at {when}.')],
            samples: ['organization' => 'Organization name', 'when' => 'a moment'],
        );
        $this->app->make(NotificationCatalogue::class)->declare($entry);
        $destination = 'placeholderChannel'.bin2hex(random_bytes(3));

        $this->callOperation('PATCH', '/api/v1/notifications/'.$entry->key, [
            'shortVersion' => ['body' => 'Edited: a change was made at {organization}.'],
            'destinations' => [['pluginId' => $posting->id->value, 'destination' => $destination]],
        ], $this->withTagOf('/api/v1/notifications/'.$entry->key, $as))->assertStatus(200);
        $this->listen($this->hook(HookName::PersonUpdated, ['personId' => $this->knownPerson()->public_id]));

        $posts = $this->outbox->to($destination);
        $this->assertCount(1, $posts);
        $this->assertTrue($posts[0]->to->isDestination());
        $this->assertStringStartsWith('Edited: a change was made at ', $posts[0]->text, 'The post is the edited wording, not the default.');
        $this->assertStringNotContainsString('{organization}', $posts[0]->text);
        $this->assertNull($posts[0]->subject, 'A post has no subject.');
    }

    public function test_a_test_send_by_no_channel_that_reaches_the_admin_is_refused(): void
    {
        $this->transport();
        [$admin, $as] = $this->signedIn([Permission::MessagesNotificationEdit]);
        $path = '/api/v1/notifications/security.roleGiven/sendTest';

        $this->callOperation('POST', $path, ['version' => 'short'], $as)->assertStatus(422)->assertJsonPath('error.code', 'channelUnsupported');
        $this->callOperation('POST', '/api/v1/notifications/'.TaskListSummaries::NEW_ITEM_KEY.'/sendTest', ['version' => 'short'], $as)->assertStatus(422)->assertJsonPath('error.code', 'channelUnsupported');
        DB::transaction(fn (): bool => $this->app->make(SuppressionListService::class)->add($this->emailOf($admin), SuppressionReason::Bounced, null));
        $this->callOperation('POST', $path, ['version' => 'long'], $as)->assertStatus(422)->assertJsonPath('error.code', 'channelUnsupported');
        $this->callOperation('POST', '/api/v1/notifications/'.SignInPagesNotices::SIGN_IN_LINK.'/sendTest', ['version' => 'short'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['version']]]);
        $this->callOperation('POST', $path, ['version' => 'fax'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['version']]]);
        $this->callOperation('POST', $path, ['version' => 'long', 'channel' => 'email'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['channel']]]);
        $this->callOperation('POST', $path, ['version' => 'long'], [...$as, 'Idempotency-Key' => 'short'])->assertStatus(400);
        $this->assertSame([], $this->outbox->carried);
        $this->assertSame([], $this->messagesOf($admin));
    }

    public function test_a_test_send_that_could_not_be_sent_is_answered_with_the_refusal_the_send_gave(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MessagesNotificationEdit]);
        $path = '/api/v1/notifications/security.roleGiven/sendTest';

        $this->transport();
        $this->outbox->refused[] = $this->emailOf($admin);
        $this->callOperation('POST', $path, ['version' => 'long'], [...$as, 'Idempotency-Key' => 'refused-'.bin2hex(random_bytes(8))])
            ->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $this->outbox->refused = [];
        $this->outbox->unavailable[$this->emailOf($admin)] = 1;
        $this->callOperation('POST', $path, ['version' => 'long'], [...$as, 'Idempotency-Key' => 'unavailable-'.bin2hex(random_bytes(8))])
            ->assertStatus(503)->assertJsonPath('error.code', 'unavailable');

        $this->assertSame([], $this->outbox->carried, 'Nothing was sent, and nothing is answered as sent.');
    }

    public function test_a_test_send_no_transport_carries_is_answered_as_no_working_channel(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesNotificationEdit]);

        $this->callOperation('POST', '/api/v1/notifications/security.roleGiven/sendTest', ['version' => 'long'], [...$as, 'Idempotency-Key' => 'no-transport-'.bin2hex(random_bytes(8))])
            ->assertStatus(422)->assertJsonPath('error.code', 'channelUnsupported');
    }

    public function test_a_test_send_is_recorded_as_a_test_and_counts_toward_no_cap(): void
    {
        $this->transport();
        $this->settings->set(NotificationSettings::OPTIONAL_PER_DAY, 1);
        $optional = $this->declareNotification(canBeTurnedOff: true);
        [$admin, $as] = $this->signedIn([Permission::MessagesNotificationEdit]);

        $this->callOperation('POST', '/api/v1/notifications/'.$optional->key.'/sendTest', ['version' => 'long'], [...$as, 'Idempotency-Key' => 'counted-'.bin2hex(random_bytes(8))])->assertStatus(202);
        $this->listen($this->hook(HookName::PersonUpdated, ['personId' => $admin->public_id]));

        $this->assertSame([true, false], array_map(static fn (Message $message): bool => $message->test, $this->messagesOf($admin)), 'The test is marked as one, and the real notice was still under the cap.');
    }
}
