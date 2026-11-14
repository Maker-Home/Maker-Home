<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Notifications\Audience;
use App\Enums\People\NotWorkingReason;
use App\Models\Notifications\Message;
use App\Models\Permissions\Role;
use App\Services\Notifications\DoNotSendList;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationSettings;
use App\Support\Permissions\StartingRoles;
use Illuminate\Support\Facades\DB;

/**
 * The operations on the catalogue of notifications (docs/design.md NTF-1, SLK-5, SLK-9): listing and
 * reading it, changing a notification's wording and shared places with a recent fresh proof, previewing
 * it, and an admin's test send, each answered as it declares and never stored along the way.
 */
final class NotificationOperationsTest extends NotificationsTestCase
{
    /** The fields of a notification, in their order. */
    private const array FIELDS = ['key', 'hook', 'audience', 'roleIds', 'channels', 'canBeTurnedOff', 'timing', 'wording', 'sharedPlaces'];

    public function test_the_catalogue_is_listed_in_key_order_and_paged(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesNotificationView]);

        $first = $this->callOperation('GET', '/api/v1/notifications?limit=2', headers: $as);

        $first->assertStatus(200);
        $this->assertSame('no-store', $first->headers->get('Cache-Control'));
        $this->assertSame(['board.personalDataKeyMade', 'board.personalDataToNewAddress'], array_column((array) $first->json('items'), 'key'));
        $this->assertSame(self::FIELDS, array_keys((array) $first->json('items.0')));
        $next = $this->callOperation('GET', '/api/v1/notifications?limit=2&cursor='.$first->json('nextCursor'), headers: $as);
        $this->assertSame(['board.providerSettingsChanged', 'board.systemAdminMade'], array_column((array) $next->json('items'), 'key'));
        $all = $this->callOperation('GET', '/api/v1/notifications?limit=200', headers: $as);
        $this->assertCount(count($this->app->make(NotificationCatalogue::class)->all()), (array) $all->json('items'), 'Every notification every part declares is listed.');
        $this->assertNull($all->json('nextCursor'));
        $this->callOperation('GET', '/api/v1/notifications?cursor=madeUp', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
        $this->callOperation('GET', '/api/v1/notifications?audience=person', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['audience']]]);
    }

    public function test_a_notification_is_read_with_what_its_part_declares_and_an_unknown_key_is_not_found(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesNotificationView]);

        $response = $this->callOperation('GET', '/api/v1/notifications/security.signInAddressChanged', headers: $as);

        $response->assertStatus(200)->assertJsonPath('hook', 'signInAddress.changed')->assertJsonPath('audience', 'person')
            ->assertJsonPath('channels', ['email', 'chatDirectMessage'])->assertJsonPath('canBeTurnedOff', false)->assertJsonPath('timing', 'atOnce')
            ->assertJsonPath('wording.0.channel', 'email')->assertJsonPath('wording.0.subject', 'Your sign-in address was changed')
            ->assertJsonPath('wording.1.subject', null)->assertJsonPath('sharedPlaces', [])->assertJsonPath('roleIds', []);
        $board = (new Role)->newQuery()->where('starting_key', StartingRoles::keyOf(StartingRoles::BOARD))->whereNull('retired_at')->orderBy('id')->pluck('public_id')->all();
        $this->callOperation('GET', '/api/v1/notifications/board.systemAdminMade', headers: $as)->assertStatus(200)
            ->assertJsonPath('audience', 'role')->assertJsonPath('roleIds', $board);
        $this->assertNotSame([], $board, 'The board\'s starting role is the one told.');
        $this->callOperation('GET', '/api/v1/notifications/security.noSuchNotice', headers: $as)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/notifications/Not-A-Key', headers: $as)->assertStatus(404);
    }

    public function test_reading_and_listing_need_the_permission_and_a_token_of_the_everything_scope(): void
    {
        [, $none] = $this->signedIn();
        [, $personal] = $this->signedIn([Permission::MessagesNotificationView], TokenScope::PersonalToken);

        $this->callOperation('GET', '/api/v1/notifications')->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', '/api/v1/notifications', headers: $none)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/notifications/people.merged', headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }

    public function test_an_admin_changes_the_wording_with_a_fresh_proof_and_it_is_sent_so(): void
    {
        $this->transport();
        [$admin, $as] = $this->signedIn([Permission::MessagesNotificationManage, Permission::MessagesNotificationView]);
        $wording = ['channel' => 'email', 'subject' => 'Password changed for {name}', 'body' => 'Dear {name}, your password changed at {when}.'];

        $response = $this->callOperation('PATCH', '/api/v1/notifications/security.passwordChanged', ['wording' => [$wording]], $as);

        $response->assertStatus(200)->assertJsonPath('wording.0', $wording)->assertJsonPath('wording.1.channel', 'chatDirectMessage');
        $this->assertSame([['fresh' => 'recent', 'operation' => 'changeNotification']], array_map(static fn (array $asked): array => ['fresh' => $asked[0]->value, 'operation' => $asked[1]], $this->proofs->asked));
        $entry = DB::table('audit_entries')->where('record_kind', 'notificationWording')->orderByDesc('id')->first();
        $this->assertNotNull($entry);
        $this->assertSame([$admin->public_id, 'changeNotification'], [$entry->actor_person_id, $entry->operation_id]);
        $this->callOperation('GET', '/api/v1/notifications/security.passwordChanged', headers: $as)->assertJsonPath('wording.0', $wording);

        $person = $this->knownPerson('Sample Member Two');
        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));
        $this->assertSame('Password changed for Sample Member Two', $this->outbox->to($this->emailOf($person))[0]->subject);

        $default = ['channel' => 'email', 'subject' => 'Your password was changed', 'body' => (string) $this->callOperation('GET', '/api/v1/notifications/security.newDevice', headers: $as)->json('wording.0.body')];
        $this->callOperation('PATCH', '/api/v1/notifications/security.passwordChanged', ['wording' => [['channel' => 'email', 'subject' => 'Your password was changed', 'body' => 'Hello {name}. The password of your {organization} account was changed at {when}. If you did not change it, tell an admin at once.']]], $as)->assertStatus(200);
        $this->assertSame(0, DB::table('notification_wordings')->where('notification_key', 'security.passwordChanged')->count(), 'Wording set back to the default leaves no row.');
        $this->assertNotSame('', $default['body']);
    }

    public function test_a_change_without_a_fresh_proof_or_the_permission_is_refused_and_writes_nothing(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesNotificationManage]);
        [, $viewer] = $this->signedIn([Permission::MessagesNotificationView]);
        $body = ['wording' => [['channel' => 'email', 'subject' => 'S', 'body' => 'B']]];

        $this->callOperation('PATCH', '/api/v1/notifications/security.roleEnded', $body, $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->proofs->given = false;
        $this->callOperation('PATCH', '/api/v1/notifications/security.roleEnded', $body, $as)->assertStatus(403)->assertJsonPath('error.code', 'freshProofNeeded');
        $this->assertSame(0, DB::table('notification_wordings')->where('notification_key', 'security.roleEnded')->count());
    }

    public function test_a_change_the_notification_cannot_take_is_refused_and_writes_nothing(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesNotificationManage]);
        $path = '/api/v1/notifications/security.roleGiven';

        $this->callOperation('PATCH', $path, [], $as)->assertStatus(400);
        $this->callOperation('PATCH', $path, ['wording' => [['channel' => 'email', 'subject' => null, 'body' => 'Hello {nickname}.']]], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['wording.0.body']]]);
        $this->callOperation('PATCH', $path, ['wording' => [['channel' => 'chatChannel', 'subject' => null, 'body' => 'Hello.']]], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['wording.0.channel']]]);
        $this->callOperation('PATCH', $path, ['wording' => [['channel' => 'email', 'body' => 'No subject field.']]], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['wording.0.subject']]]);
        foreach ([['channel' => 'email', 'subject' => null, 'body' => 'Hi.'], ['channel' => 'email', 'subject' => '  ', 'body' => 'Hi.'], ['channel' => 'chatDirectMessage', 'subject' => 'A subject', 'body' => 'Hi.']] as $wrongSubject) {
            $this->callOperation('PATCH', $path, ['wording' => [$wrongSubject]], $as)
                ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['wording.0.subject']]]);
        }
        $this->callOperation('PATCH', $path, ['wording' => [['channel' => 'email', 'subject' => null, 'body' => 'Hi.', 'html' => '<b>Hi</b>']]], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['wording.0.html']]]);
        $this->callOperation('PATCH', $path, ['sharedPlaces' => [['providerId' => $this->unknownId()->value, 'place' => 'placeholderChannel']]], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['sharedPlaces']]]);
        $this->assertSame(0, DB::table('notification_wordings')->where('notification_key', 'security.roleGiven')->count());
    }

    public function test_a_board_notice_reworded_without_a_value_its_default_names_is_refused_and_one_that_keeps_them_is_taken(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesNotificationManage]);
        $path = '/api/v1/notifications/board.systemAdminMade';

        foreach (['Hello {name}.', 'Hello {name}. {person} was made a system admin of {organization}.'] as $saysNothing) {
            $refused = $this->callOperation('PATCH', $path, ['wording' => [['channel' => 'chatDirectMessage', 'subject' => null, 'body' => $saysNothing]]], $as);
            $refused->assertStatus(422)->assertJsonPath('error.code', 'wordingDropsParameter')->assertJsonStructure(['error' => ['fields' => ['wording.0.body']]]);
            $this->assertAnswersAsDeclared($refused);
        }
        $this->assertSame(0, DB::table('notification_wordings')->where('notification_key', 'board.systemAdminMade')->count());
        $kept = 'At {when}, {person} was given {record}, and is now a system admin of {organization}. Hello {name}.';
        $this->callOperation('PATCH', $path, ['wording' => [['channel' => 'chatDirectMessage', 'subject' => null, 'body' => $kept]]], $as)->assertStatus(200);
        $this->assertSame(1, DB::table('notification_wordings')->where('notification_key', 'board.systemAdminMade')->count());

        $default = 'Hello {name}. {person} was given the role {record}, which makes them a system admin of {organization}, at {when}.';
        $this->callOperation('PATCH', $path, ['wording' => [['channel' => 'chatDirectMessage', 'subject' => null, 'body' => $default]]], $as)->assertStatus(200);
        $this->callOperation('PATCH', '/api/v1/notifications/security.roleEnded', ['wording' => [['channel' => 'chatDirectMessage', 'subject' => null, 'body' => 'A role ended.']]], $as)->assertStatus(200);
        $this->callOperation('PATCH', '/api/v1/notifications/security.roleEnded', ['wording' => [['channel' => 'chatDirectMessage', 'subject' => null, 'body' => 'Hello {name}. A role you held in {organization} ended at {when}.']]], $as)->assertStatus(200);
        $this->assertSame(0, DB::table('notification_wordings')->whereIn('notification_key', ['board.systemAdminMade', 'security.roleEnded'])->count(), 'A notice the person it is about receives may say less.');
    }

    public function test_a_notification_to_a_shared_place_takes_places_at_a_transport_that_posts_to_one(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesNotificationManage]);
        $entry = $this->declareNotification(audience: Audience::Channel);
        $posting = $this->transport(['carriesChat', 'toSharedPlace']);
        $directOnly = $this->transport(['carriesChat']);
        $path = '/api/v1/notifications/'.$entry->key;

        $this->callOperation('PATCH', $path, ['sharedPlaces' => [['providerId' => $directOnly->id->value, 'place' => 'placeholderChannel']]], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['sharedPlaces.0.providerId']]]);
        $this->callOperation('PATCH', $path, ['sharedPlaces' => [['providerId' => $this->unknownId()->value, 'place' => 'placeholderChannel']]], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $changed = $this->callOperation('PATCH', $path, ['sharedPlaces' => [['providerId' => $posting->id->value, 'place' => 'placeholderChannel'], ['providerId' => $posting->id->value, 'place' => 'otherPlaceholderChannel']]], $as);
        $changed->assertStatus(200)->assertJsonPath('sharedPlaces', [['providerId' => $posting->id->value, 'place' => 'placeholderChannel'], ['providerId' => $posting->id->value, 'place' => 'otherPlaceholderChannel']]);
        $this->callOperation('PATCH', $path, ['sharedPlaces' => [['providerId' => $posting->id->value, 'place' => 'otherPlaceholderChannel']]], $as)
            ->assertStatus(200)->assertJsonPath('sharedPlaces', [['providerId' => $posting->id->value, 'place' => 'otherPlaceholderChannel']]);
    }

    public function test_a_preview_fills_the_saved_or_the_unsaved_wording_with_made_up_values_and_stores_nothing(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesNotificationManage]);
        $path = '/api/v1/notifications/security.newDevice/previews';
        $before = [DB::table('messages')->count(), DB::table('audit_entries')->count()];

        $saved = $this->callOperation('POST', $path, ['channel' => 'email'], $as);
        $unsaved = $this->callOperation('POST', $path, ['channel' => 'chatDirectMessage', 'wording' => ['channel' => 'chatDirectMessage', 'subject' => null, 'body' => 'Hi {name} <there>']], $as);

        $saved->assertStatus(200)->assertJsonPath('channel', 'email')->assertJsonPath('subject', 'A new device signed in to your account');
        $this->assertStringContainsString('Hello Sample Person.', (string) $saved->json('body'));
        $unsaved->assertStatus(200)->assertJsonPath('subject', null)->assertJsonPath('body', 'Hi Sample Person <there>');
        $this->assertSame($before, [DB::table('messages')->count(), DB::table('audit_entries')->count()], 'Nothing is sent and nothing is stored.');
        $this->assertSame([], $this->outbox->carried);
        $this->callOperation('POST', $path, ['channel' => 'chatChannel'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['channel']]]);
        $this->callOperation('POST', $path, ['channel' => 'email', 'wording' => ['channel' => 'chatDirectMessage', 'subject' => null, 'body' => 'x']], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['wording.channel']]]);
        $this->callOperation('POST', $path, ['channel' => 'email', 'wording' => ['channel' => 'email', 'subject' => null, 'body' => '{secretThing}']], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['wording.body']]]);
        $this->callOperation('POST', $path, ['channel' => 'chatDirectMessage', 'wording' => ['channel' => 'chatDirectMessage', 'subject' => 'Hi', 'body' => 'x']], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['wording.subject']]]);
        $this->callOperation('POST', $path, ['channel' => 'email', 'send' => true], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['send']]]);
    }

    public function test_a_test_send_goes_to_the_admin_alone_once_for_each_idempotency_key(): void
    {
        $this->transport();
        [$admin, $as] = $this->signedIn([Permission::MessagesNotificationManage]);
        $headers = [...$as, 'Idempotency-Key' => 'test-send-'.bin2hex(random_bytes(8))];
        $path = '/api/v1/notifications/security.roleGiven/tests';

        $first = $this->callOperation('POST', $path, ['channel' => 'email'], $headers);
        $repeat = $this->callOperation('POST', $path, ['channel' => 'email'], $headers);

        $first->assertStatus(202);
        $repeat->assertStatus(202);
        $this->assertSame('', (string) $first->getContent());
        $this->assertCount(1, $this->outbox->carried, 'A repeat with the same key sends nothing.');
        $this->assertCount(1, $this->outbox->to($this->emailOf($admin)));
        $this->assertStringContainsString('Hello Sample Person.', $this->outbox->carried[0]['message']->text, 'It is filled with the made-up values.');
        $this->assertSame([['email', 'sent']], $this->channelStates($admin), 'It is on the admin\'s own record.');
        $this->assertTrue($this->messagesOf($admin)[0]->test, 'It is recorded as a test.');
        $this->callOperation('POST', $path, ['channel' => 'email'], [...$as, 'Idempotency-Key' => 'another-send-'.bin2hex(random_bytes(8))])->assertStatus(202);
        $this->assertCount(2, $this->outbox->carried);
    }

    public function test_a_test_send_to_a_channel_the_admin_has_no_working_address_on_is_refused(): void
    {
        $this->transport();
        [$admin, $as] = $this->signedIn([Permission::MessagesNotificationManage]);
        $path = '/api/v1/notifications/security.roleGiven/tests';

        $this->callOperation('POST', $path, ['channel' => 'chatDirectMessage'], $as)->assertStatus(422)->assertJsonPath('error.code', 'noWorkingChannel');
        DB::transaction(fn (): bool => $this->app->make(DoNotSendList::class)->add($this->emailOf($admin), NotWorkingReason::Bounced, null));
        $this->callOperation('POST', $path, ['channel' => 'email'], $as)->assertStatus(422)->assertJsonPath('error.code', 'noWorkingChannel');
        $this->callOperation('POST', $path, ['channel' => 'fax'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['channel']]]);
        $this->callOperation('POST', $path, ['channel' => 'email'], [...$as, 'Idempotency-Key' => 'short'])->assertStatus(400);
        $this->assertSame([], $this->outbox->carried);
        $this->assertSame([], $this->messagesOf($admin));
    }

    public function test_a_test_send_that_could_not_be_sent_is_answered_with_the_refusal_the_send_gave(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MessagesNotificationManage]);
        $path = '/api/v1/notifications/security.roleGiven/tests';

        $this->transport();
        $this->outbox->refused[] = $this->emailOf($admin);
        $this->callOperation('POST', $path, ['channel' => 'email'], [...$as, 'Idempotency-Key' => 'refused-'.bin2hex(random_bytes(8))])
            ->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $this->outbox->refused = [];
        $this->outbox->unavailable[$this->emailOf($admin)] = 1;
        $this->callOperation('POST', $path, ['channel' => 'email'], [...$as, 'Idempotency-Key' => 'unavailable-'.bin2hex(random_bytes(8))])
            ->assertStatus(503)->assertJsonPath('error.code', 'unavailable');

        $this->assertSame([], $this->outbox->carried, 'Nothing was sent, and nothing is answered as sent.');
    }

    public function test_a_test_send_no_transport_carries_is_answered_as_no_working_channel(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesNotificationManage]);

        $this->callOperation('POST', '/api/v1/notifications/security.roleGiven/tests', ['channel' => 'email'], [...$as, 'Idempotency-Key' => 'no-transport-'.bin2hex(random_bytes(8))])
            ->assertStatus(422)->assertJsonPath('error.code', 'noWorkingChannel');
    }

    public function test_a_test_send_is_recorded_as_a_test_and_counts_toward_no_cap(): void
    {
        $this->transport();
        $this->settings->set(NotificationSettings::OPTIONAL_PER_DAY, 1);
        $optional = $this->declareNotification(canBeTurnedOff: true);
        [$admin, $as] = $this->signedIn([Permission::MessagesNotificationManage]);

        $this->callOperation('POST', '/api/v1/notifications/'.$optional->key.'/tests', ['channel' => 'email'], [...$as, 'Idempotency-Key' => 'counted-'.bin2hex(random_bytes(8))])->assertStatus(202);
        $this->listen($this->hook(HookName::PersonUpdated, ['personId' => $admin->public_id]));

        $this->assertSame([true, false], array_map(static fn (Message $message): bool => $message->test, $this->messagesOf($admin)), 'The test is marked as one, and the real notice was still under the cap.');
    }
}
