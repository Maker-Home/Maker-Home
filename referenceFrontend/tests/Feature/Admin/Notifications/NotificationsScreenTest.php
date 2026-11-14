<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Notifications;

use App\ApiClient\PermissionKey;
use Tests\Feature\Admin\IntegrationScreenTestCase;

/**
 * The notifications screens (docs/design.md NTF-1, MSG-2, MSG-8, SLK-5): the catalogue listed and one
 * notification read, its wording and shared places changed, previewed with wording saved or not, and a
 * test sent to the person alone; the fresh proof the change asks for; each refusal in the API's words;
 * and nothing offered to a person without the permission.
 */
final class NotificationsScreenTest extends IntegrationScreenTestCase
{
    private const string KEY = 'membershipLapsed';

    private const string PATH = '/api/v1/notifications/'.self::KEY;

    public function test_the_catalogue_is_listed_and_paged_on(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);
        $this->api->answer('GET', '/api/v1/notifications', 200, ['items' => [self::notification()], 'nextCursor' => 'nextNotifications']);

        $response = $this->get('/admin/notifications');

        $response->assertOk();
        self::assertAnAdminPage($response);
        self::assertMenuOffers($response, 'Notifications', true);
        $response->assertSeeInOrder([self::KEY, 'membership.lapsed', 'The person concerned', 'Email, Chat direct message', 'At a decent hour', 'No']);
        $response->assertSee('href="http://localhost/admin/notifications?cursor=nextNotifications"', false);
    }

    public function test_a_person_without_the_permission_is_not_offered_the_screen(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/notifications', 403, self::refusal('permissionMissing', 'You may not read the catalogue.'));

        $response = $this->get('/admin/notifications');

        $response->assertForbidden()->assertSee('You may not read the catalogue.');
        self::assertMenuOffers($response, 'Notifications', false);
    }

    public function test_one_notification_shows_its_wording_in_a_form_with_a_preview_and_a_test_for_each_channel(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationManage);
        $this->api->answer('GET', self::PATH, 200, self::notification());

        $response = $this->get('/admin/notifications/'.self::KEY);

        $response->assertOk();
        self::assertAnAdminPage($response);
        $response->assertSee('name="wording[email][subject]" value="Your membership has lapsed"', false);
        $response->assertSee('Hello {name}, your membership lapsed on {lapsedOn}.');
        $response->assertDontSee('name="wording[chatDirectMessage][subject]"', false);
        $response->assertSee('name="previewChannel" value="chatDirectMessage"', false);
        $response->assertSee('Send a test by email')->assertSee('Send a test by chat direct message');
        $response->assertDontSee('data-testid="sharedPlaces"', false);
    }

    public function test_a_channel_the_frontend_does_not_know_is_shown_as_its_text_and_offered_no_form(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationManage);
        $this->api->answerWithAValueAdded('GET', self::PATH, 200, self::notification([
            'channels' => ['email', 'pager'],
            'wording' => [
                ['channel' => 'email', 'subject' => 'Your membership has lapsed', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.'],
                ['channel' => 'pager', 'subject' => null, 'body' => 'Lapsed.'],
            ],
        ]));

        $response = $this->get('/admin/notifications/'.self::KEY);

        $response->assertOk();
        $response->assertSee('Email, pager');
        $response->assertSee('name="wording[email][subject]" value="Your membership has lapsed"', false);
        $response->assertDontSee('name="wording[pager][body]"', false);
    }

    public function test_a_person_who_may_only_read_sees_the_wording_and_no_form(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);
        $this->api->answer('GET', self::PATH, 200, self::notification());

        $response = $this->get('/admin/notifications/'.self::KEY);

        $response->assertOk()->assertSee('Your membership has lapsed');
        $response->assertDontSee('data-testid="wordingForm"', false)->assertDontSee('data-testid="testForm"', false);
    }

    public function test_saving_sends_only_the_channel_whose_wording_changed_and_nothing_when_none_did(): void
    {
        $this->holding(PermissionKey::MessagesNotificationManage);
        $this->api->always('GET', self::PATH, 200, self::notification());
        $this->api->answer('PATCH', self::PATH, 200, self::notification());

        $this->post('/admin/notifications/'.self::KEY.'/wording', ['wording' => [
            'email' => ['subject' => 'Your membership has ended', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.'],
            'chatDirectMessage' => ['body' => 'Your membership lapsed.'],
        ]])->assertRedirect('http://localhost/admin/notifications/'.self::KEY)->assertSessionHas('admin.done', 'The notification was saved.');
        $this->assertSame(['wording' => [
            ['channel' => 'email', 'subject' => 'Your membership has ended', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.'],
        ]], $this->onlyCallTo('PATCH', self::PATH)['body']);

        $this->post('/admin/notifications/'.self::KEY.'/wording', ['wording' => [
            'email' => ['subject' => 'Your membership has lapsed', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.'],
            'chatDirectMessage' => ['body' => 'Your membership lapsed.'],
        ]])->assertSessionHas('admin.done', 'Nothing was changed.');
        $this->assertCount(1, $this->api->callsTo('PATCH', self::PATH));
    }

    public function test_the_page_draws_what_it_shows_and_a_change_made_since_by_another_admin_is_not_put_back(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationManage);
        $this->api->answer('GET', self::PATH, 200, self::notification());
        $page = $this->get('/admin/notifications/'.self::KEY)->assertOk();
        $page->assertSee('name="drawn[wording][email][subject]" value="Your membership has lapsed"', false);
        $page->assertSee('name="drawn[wording][chatDirectMessage][body]" value="Your membership lapsed."', false)->assertDontSee('name="drawn[wording][chatDirectMessage][subject]"', false);
        self::assertAnAdminPage($page);
        $this->api->answer('GET', self::PATH, 200, self::notification(['wording' => [
            ['channel' => 'email', 'subject' => 'Changed by another admin', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.'],
            ['channel' => 'chatDirectMessage', 'subject' => null, 'body' => 'Your membership lapsed.'],
        ]]));
        $this->api->answer('PATCH', self::PATH, 200, self::notification());
        $drawn = [
            'email' => ['subject' => 'Your membership has lapsed', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.'],
            'chatDirectMessage' => ['body' => 'Your membership lapsed.'],
        ];

        $this->post('/admin/notifications/'.self::KEY.'/wording', [
            'wording' => [...$drawn, 'chatDirectMessage' => ['body' => 'Your membership has lapsed: renew it to come back.']],
            'drawn' => ['wording' => $drawn],
        ]);

        $this->assertSame(['wording' => [
            ['channel' => 'chatDirectMessage', 'subject' => null, 'body' => 'Your membership has lapsed: renew it to come back.'],
        ]], $this->onlyCallTo('PATCH', self::PATH)['body']);
    }

    public function test_shared_places_changed_since_by_another_admin_are_not_put_back_and_unshown_places_are_never_sent(): void
    {
        $this->holding(PermissionKey::MessagesNotificationManage);
        $this->api->answer('GET', self::PATH, 200, self::notification(['audience' => 'channel', 'channels' => ['chatChannel'], 'wording' => [['channel' => 'chatChannel', 'subject' => null, 'body' => 'A class was published.']], 'sharedPlaces' => [['providerId' => 'ChatProviderId00000001', 'place' => 'placeAddedMeanwhile']]]));
        $this->api->answer('GET', self::PATH, 200, self::notification(['sharedPlaces' => [['providerId' => 'ChatProviderId00000001', 'place' => 'sampleChannel']]]));
        $this->api->answer('PATCH', self::PATH, 200, self::notification());

        $this->post('/admin/notifications/'.self::KEY.'/wording', [
            'wording' => ['chatChannel' => ['body' => 'A class was published.']],
            'places' => [['providerId' => '', 'place' => '']],
            'drawn' => ['wording' => ['chatChannel' => ['body' => 'A class was published.']], 'placeCount' => '0'],
        ])->assertSessionHas('admin.done', 'Nothing was changed.');
        $this->post('/admin/notifications/'.self::KEY.'/wording', ['wording' => [
            'email' => ['subject' => 'Your membership has ended', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.'],
        ]]);

        $this->assertSame(['wording' => [
            ['channel' => 'email', 'subject' => 'Your membership has ended', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.'],
        ]], $this->onlyCallTo('PATCH', self::PATH)['body'], 'A form that showed no shared places sends none.');
    }

    public function test_a_notification_told_to_a_shared_place_edits_its_places(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationManage);
        $shared = self::notification(['audience' => 'channel', 'channels' => ['chatChannel'], 'wording' => [['channel' => 'chatChannel', 'subject' => null, 'body' => 'A class was published.']], 'sharedPlaces' => [['providerId' => 'ChatProviderId00000001', 'place' => 'sampleChannel']]]);
        $this->api->always('GET', self::PATH, 200, $shared);

        $this->get('/admin/notifications/'.self::KEY)
            ->assertSee('data-testid="sharedPlaces"', false)
            ->assertSee('name="places[0][place]" value="sampleChannel"', false)
            ->assertSee('name="places[1][place]" value=""', false)
            ->assertSee('name="drawn[placeCount]" value="1"', false)->assertSee('name="drawn[places][0][place]" value="sampleChannel"', false);
        $this->api->answer('PATCH', self::PATH, 200, $shared);

        $this->post('/admin/notifications/'.self::KEY.'/wording', [
            'wording' => ['chatChannel' => ['body' => 'A class was published.']],
            'places' => [['providerId' => '', 'place' => ''], ['providerId' => 'ChatProviderId00000001', 'place' => 'anotherChannel']],
        ]);
        $this->assertSame(['sharedPlaces' => [['providerId' => 'ChatProviderId00000001', 'place' => 'anotherChannel']]], $this->onlyCallTo('PATCH', self::PATH)['body']);
    }

    public function test_a_refused_wording_is_marked_on_its_field_and_kept_in_the_form(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationManage);
        $this->api->always('GET', self::PATH, 200, self::notification());
        $this->api->answer('PATCH', self::PATH, 400, self::refusal('malformed', 'The wording needs another look.', ['wording.1.body' => 'It names a field the notification does not have.']));

        $this->post('/admin/notifications/'.self::KEY.'/wording', ['wording' => [
            'email' => ['subject' => 'Your membership has lapsed', 'body' => 'Your membership has lapsed.'],
            'chatDirectMessage' => ['body' => 'Hello {unknown}, typed and not saved.'],
        ]])->assertRedirect('http://localhost/admin/notifications/'.self::KEY);

        $page = $this->get('/admin/notifications/'.self::KEY);

        $sent = $this->onlyCallTo('PATCH', self::PATH)['body'];
        $this->assertIsArray($sent);
        $this->assertSame('chatDirectMessage', $sent['wording'][1]['channel'], 'The refusal names the second wording sent.');
        $page->assertSee('The wording needs another look.')->assertSee('It names a field the notification does not have.');
        $page->assertSee('class="form-control is-invalid" id="body1"', false)->assertDontSee('class="form-control is-invalid" id="body0"', false);
        $page->assertSee('Hello {unknown}, typed and not saved.');
    }

    public function test_a_refused_shared_place_is_marked_on_its_row_and_its_provider_is_chosen_by_name(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationManage, PermissionKey::SystemProviderView);
        $shared = self::notification(['audience' => 'channel', 'channels' => ['chatChannel'], 'wording' => [['channel' => 'chatChannel', 'subject' => null, 'body' => 'A class was published.']], 'sharedPlaces' => []]);
        $this->api->always('GET', self::PATH, 200, $shared);
        $this->api->always('GET', '/api/v1/providers', 200, ['items' => [self::transport()], 'nextCursor' => null]);
        $this->api->answer('PATCH', self::PATH, 400, self::refusal('malformed', 'A shared place needs another look.', ['sharedPlaces.0.place' => 'There is no such place.']));

        $this->post('/admin/notifications/'.self::KEY.'/wording', [
            'wording' => ['chatChannel' => ['body' => 'A class was published.']],
            'places' => [['providerId' => '', 'place' => ''], ['providerId' => 'ChatProviderId00000001', 'place' => 'noSuchChannel']],
        ])->assertRedirect('http://localhost/admin/notifications/'.self::KEY);
        $page = $this->get('/admin/notifications/'.self::KEY);

        $page->assertSee('There is no such place.')->assertSee('class="form-control is-invalid" id="placeName1" name="places[1][place]" value="noSuchChannel"', false);
        $page->assertSee('<option value="ChatProviderId00000001" selected>Sample chat</option>', false);
        $this->assertSame(['capability' => 'messageTransport', 'limit' => '200'], $this->api->callsTo('GET', '/api/v1/providers')[0]['query']);
    }

    public function test_saving_asks_for_a_recent_proof_and_finishes_with_the_kept_wording(): void
    {
        $this->holding(PermissionKey::MessagesNotificationManage);
        $this->api->always('GET', self::PATH, 200, self::notification());
        $this->api->answer('PATCH', self::PATH, 403, self::freshProofNeeded());
        $this->proofAddressAnswered();
        $wording = ['email' => ['subject' => 'Changed', 'body' => 'Changed body.'], 'chatDirectMessage' => ['body' => 'Your membership lapsed.']];

        $this->post('/admin/notifications/'.self::KEY.'/wording', ['wording' => $wording])
            ->assertRedirectContains('/freshProof/prove?state=');
        $body = $this->onlyCallTo('POST', '/api/v1/freshProofRequests')['body'];
        $this->assertIsArray($body);
        $this->assertSame(['changeNotification', ['notificationKey' => self::KEY]], [$body['operationId'], $body['pathParameters']]);
        $this->api->answer('PATCH', self::PATH, 200, self::notification());

        $this->sendAgainAfterTheProof('POST', '/admin/notifications/'.self::KEY.'/wording')->assertSessionHas('admin.done', 'The notification was saved.');
        $sent = $this->api->callsTo('PATCH', self::PATH)[1]['body'];
        $this->assertIsArray($sent);
        $this->assertSame(['channel' => 'email', 'subject' => 'Changed', 'body' => 'Changed body.'], $sent['wording'][0]);
    }

    public function test_a_preview_sends_the_wording_in_the_form_and_shows_what_would_be_sent(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationManage);
        $this->api->answer('POST', self::PATH.'/previews', 200, ['channel' => 'email', 'subject' => 'Unsaved subject', 'body' => 'Hello Sample Person, <b>unsaved</b>.']);

        $this->post('/admin/notifications/'.self::KEY.'/previews', ['previewChannel' => 'email', 'wording' => ['email' => ['subject' => 'Unsaved subject', 'body' => 'Hello {name}, unsaved.']]])
            ->assertRedirect('http://localhost/admin/notifications/'.self::KEY.'#preview');
        $this->assertSame(['channel' => 'email', 'wording' => ['channel' => 'email', 'subject' => 'Unsaved subject', 'body' => 'Hello {name}, unsaved.']], $this->onlyCallTo('POST', self::PATH.'/previews')['body']);
        $this->api->answer('GET', self::PATH, 200, self::notification());

        $page = $this->get('/admin/notifications/'.self::KEY);

        $page->assertSee('data-testid="preview"', false)->assertSee('Preview by email');
        $page->assertSee('Hello Sample Person, &lt;b&gt;unsaved&lt;/b&gt;.', false);
        $page->assertSee('name="wording[email][subject]" value="Unsaved subject"', false);
        $this->assertSame([], $this->api->callsTo('PATCH', self::PATH));
    }

    public function test_a_test_is_sent_with_the_pages_idempotency_key_and_one_that_cannot_be_sent_is_refused(): void
    {
        $this->holding(PermissionKey::MessagesNotificationManage);
        $this->api->answer('POST', self::PATH.'/tests', 202);

        $this->post('/admin/notifications/'.self::KEY.'/tests', ['channel' => 'email', 'idempotencyKey' => 'pageKey0'])
            ->assertSessionHas('admin.done', 'A test was sent to you alone, by email. It is marked as a test.');
        $call = $this->onlyCallTo('POST', self::PATH.'/tests');
        $this->assertSame(['channel' => 'email'], $call['body']);
        $this->assertSame('pageKey0', $call['headers']['Idempotency-Key'] ?? null);

        $this->api->answer('POST', self::PATH.'/tests', 422, self::refusal('noWorkingChannel', 'You have no working chat account to send a test to.'));
        $this->post('/admin/notifications/'.self::KEY.'/tests', ['channel' => 'chatDirectMessage', 'idempotencyKey' => 'pageKey1'])
            ->assertSessionHas('admin.refusal', ['code' => 'noWorkingChannel', 'message' => 'You have no working chat account to send a test to.', 'fields' => []])
            ->assertSessionMissing('admin.done');
    }

    public function test_a_notification_the_api_does_not_find_is_its_refusal(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);
        $this->api->answer('GET', self::PATH, 404, self::refusal('notFound', 'There is no such notification.'));

        $this->get('/admin/notifications/'.self::KEY)->assertNotFound()->assertSee('There is no such notification.');
    }

    /**
     * A notification as `readNotification` answers it.
     *
     * @param  array<string, mixed>  $overrides  Fields to change.
     * @return array<string, mixed>
     */
    private static function notification(array $overrides = []): array
    {
        return [...[
            'key' => self::KEY,
            'hook' => 'membership.lapsed',
            'audience' => 'person',
            'roleIds' => [],
            'channels' => ['email', 'chatDirectMessage'],
            'canBeTurnedOff' => false,
            'timing' => 'decentHour',
            'wording' => [
                ['channel' => 'email', 'subject' => 'Your membership has lapsed', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.'],
                ['channel' => 'chatDirectMessage', 'subject' => null, 'body' => 'Your membership lapsed.'],
            ],
            'sharedPlaces' => [],
        ], ...$overrides];
    }

    /**
     * A message transport as `listProviders` answers it.
     *
     * @return array<string, mixed>
     */
    private static function transport(): array
    {
        return [
            'id' => 'ChatProviderId00000001',
            'name' => 'Sample chat',
            'capability' => 'messageTransport',
            'interfaceVersion' => '1.0',
            'state' => 'inUse',
            'fits' => true,
            'unfitReason' => null,
            'abilities' => [],
            'settings' => [],
            'leastAuthority' => null,
            'incomingWebhookAddress' => null,
            'listensTo' => [],
            'recentFaultCount' => 0,
        ];
    }
}
