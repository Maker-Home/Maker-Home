<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Notifications;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Notifications\ShowNotification;
use App\Http\Middleware\AnswerModal;
use App\Support\Kit\NoPermission;
use Dom\HTMLDocument;
use Tests\Feature\Admin\IntegrationScreenTestCase;
use Tests\Support\InPlace;
use Tests\Support\PluginAnswers;

/**
 * The notifications screens (docs/design.md NTF-1, MSG-2, MSG-8, SLK-5, D201): the catalogue listed and
 * one notification read with its long and its short version and the channels that carry each, either
 * version and the shared places changed, a version previewed with wording saved or not, and a test of a
 * version sent to the person alone; the reauthentication the change asks for; each refusal in the API's words;
 * and each change drawn disabled for a person without the permission, and no channel ever asked for.
 */
final class NotificationsScreenTest extends IntegrationScreenTestCase
{
    /** The version tag of the notification as {@see notification()} gives it, which the form drawn from it sends back. */
    private const string TAG = '"r819709b7a4088ef1a743ef8693c266b9"';

    private const string KEY = 'membershipLapsed';

    private const string PATH = '/api/v1/notifications/'.self::KEY;

    public function test_the_catalogue_is_listed_and_paged_on(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);
        $this->api->answer('GET', '/api/v1/notifications', 200, ['items' => [self::notification()], 'previousCursor' => null, 'nextCursor' => 'nextNotifications']);

        $response = $this->get('/admin/notifications');

        $response->assertOk();
        self::assertAnAdminPage($response);
        self::assertMenuOffers($response, 'Notifications', true);
        $response->assertSeeInOrder(['/admin/notifications/'.self::KEY.'">Membership lapsed</a>', '<td data-label="Sent when">Membership lapsed</td>', 'The person concerned', 'Email, Chat direct message', 'At a decent hour', 'No'], false);
        $response->assertDontSee('membership.lapsed');
        $response->assertSee('href="http://localhost/admin/notifications?cursor=nextNotifications"', false);
    }

    public function test_the_catalogue_asks_its_total_on_every_page_and_says_it_beside_the_links(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);
        $this->api->answer('GET', '/api/v1/notifications', 200, ['items' => [self::notification()], 'previousCursor' => null, 'nextCursor' => 'nextNotifications', 'totalSize' => 1204, 'totalSizeIsMore' => false]);
        $this->api->answer('GET', '/api/v1/notifications', 200, ['items' => [self::notification()], 'previousCursor' => null, 'nextCursor' => null, 'totalSize' => 1204, 'totalSizeIsMore' => false]);

        $first = $this->get('/admin/notifications')->assertOk();
        $last = $this->get('/admin/notifications?cursor=nextNotifications')->assertOk();

        $first->assertSeeInOrder(['data-testid="listTotal">1,204 total</span>', 'data-testid="cursorPages"'], false);
        $last->assertSee('data-testid="listTotal">1,204 total</span>', false);
        $this->assertSame(['true', 'true'], array_column(array_column($this->api->callsTo('GET', '/api/v1/notifications'), 'query'), 'returnTotalSize'), 'Every page asks for the total, so the number shown is one the server just counted.');
        $this->assertStringNotContainsString('1204', (string) $first->getContent(), 'No total travels in an address.');
    }

    public function test_a_notification_and_its_trigger_are_named_in_words_and_never_by_their_keys(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);
        $this->api->answer('GET', '/api/v1/notifications', 200, ['items' => [
            self::notification(['key' => 'security.passwordChanged', 'hook' => 'password.changed']),
            self::notification(['key' => 'signIn.link', 'hook' => null]),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/notifications')->assertOk();

        $response->assertSeeInOrder(['>Security: password changed</a>', '>Password changed</td>', '>Sign in: link</a>', '<td data-label="Sent when">—</td>'], false);
        $response->assertDontSee('>security.passwordChanged<', false)->assertDontSee('>password.changed<', false)->assertDontSee('Not a hook');
    }

    public function test_one_notification_is_titled_in_words_and_shows_its_key_once_under_what_it_is(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);
        $this->api->answer('GET', self::PATH, 200, self::notification(['hook' => null]));

        $response = $this->get('/admin/notifications/'.self::KEY)->assertOk();

        $response->assertSee('<title>Membership lapsed', false)->assertSee('<h1 class="page-title">Membership lapsed</h1>', false);
        $response->assertSee('href="http://localhost/admin/notifications"', false);
        $response->assertSeeInOrder(['data-testid="definition"', 'Sent when', '<dd class="col-sm-7">—</dd>', 'Key', '<code>'.self::KEY.'</code>'], false);
        $this->assertSame(1, substr_count((string) $response->getContent(), '>'.self::KEY.'<'), 'The key is shown once, as the name it is found by.');
    }

    public function test_a_person_without_the_permission_is_not_offered_the_screen(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/notifications', 403, self::refusal('permissionMissing', 'You may not read the catalogue.'));

        $response = $this->get('/admin/notifications');

        $response->assertForbidden()->assertSee('You may not read the catalogue.');
        self::assertMenuOffers($response, 'Notifications', false);
    }

    public function test_one_notification_shows_each_version_with_the_channels_that_carry_it_a_preview_and_a_test(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit);
        $this->api->always('GET', self::PATH, 200, self::notification());

        $response = $this->get('/admin/notifications/'.self::KEY);
        $form = $this->get('/admin/notifications/'.self::KEY.'/edit')->assertOk();

        $response->assertOk();
        self::assertAnAdminPage($response);
        $response->assertSeeInOrder(['Long version', 'Sent by email.', 'Subject', 'Your membership has lapsed', 'Message', 'Hello {name}, your membership lapsed on {lapsedOn}.', 'Short version', 'Sent by chat direct message.']);
        $response->assertDontSee('name="longVersion[subject]"', false);
        $response->assertSee('Send a test of the long version')->assertSee('Send a test of the short version');
        $response->assertDontSee('data-testid="sharedPlaces"', false);
        $form->assertSeeInOrder(['data-mh-modal-body', 'Edit the text', 'Long version', 'Short version', 'Cancel', 'Save'], false);
        $form->assertSee('name="longVersion[subject]" value="Your membership has lapsed"', false);
        $form->assertDontSee('name="shortVersion[subject]"', false);
        $form->assertSee('name="previewVersion" value="long"', false)->assertSee('name="previewVersion" value="short"', false);
        $form->assertDontSee('name="channel"', false);
    }

    public function test_a_notification_by_email_alone_shows_the_long_version_alone(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit);
        $emailOnly = self::notification(['channels' => ['email']]);
        unset($emailOnly['shortVersion']);
        $this->api->always('GET', self::PATH, 200, $emailOnly);

        $response = $this->get('/admin/notifications/'.self::KEY);

        $response->assertOk()->assertSee('Long version')->assertDontSee('Short version');
        $response->assertDontSee('Send a test of the short version');
        $this->get('/admin/notifications/'.self::KEY.'/edit')->assertOk()->assertDontSee('name="shortVersion[body]"', false);
    }

    public function test_a_channel_the_frontend_does_not_know_is_named_as_its_text(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit);
        $this->api->answerWithAValueAdded('GET', self::PATH, 200, self::notification([
            'channels' => ['email', 'chatDirectMessage', 'pager'],
            'shortVersion' => ['body' => 'Your membership lapsed.', 'channels' => ['chatDirectMessage', 'pager']],
        ]));

        $response = $this->get('/admin/notifications/'.self::KEY);

        $response->assertOk();
        $response->assertSee('Email, Chat direct message, pager');
        $response->assertSee('Sent by chat direct message and pager.');
    }

    public function test_a_person_who_may_only_read_sees_the_wording_in_a_disabled_form_and_each_act_disabled(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);
        $this->api->always('GET', self::PATH, 200, self::notification());

        $response = $this->get('/admin/notifications/'.self::KEY);
        $form = $this->get('/admin/notifications/'.self::KEY.'/edit')->assertOk();

        $response->assertOk()->assertSee('Your membership has lapsed')->assertSeeInOrder(['Short version', 'Sent by chat direct message.', 'Your membership lapsed.']);
        $page = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
        $formPage = HTMLDocument::createFromString((string) $form->getContent(), LIBXML_NOERROR);
        $this->assertNotNull($formPage->querySelector('form[data-testid="wordingForm"] fieldset[disabled]'), 'The text is drawn in a disabled form.');
        foreach (['editText' => $page, 'sendTest-long' => $page, 'sendTest-short' => $page, 'preview-long' => $formPage, 'preview-short' => $formPage, 'modalSave' => $formPage] as $testid => $drawnOn) {
            $control = $drawnOn->querySelector('[data-testid="'.$testid.'"]');
            $this->assertNotNull($control, $testid.' is drawn.');
            $this->assertSame('BUTTON', $control->tagName);
            $this->assertTrue($control->hasAttribute('disabled'), $testid.' is disabled.');
            $this->assertSame(NoPermission::WORDS, $control->getAttribute('title'));
            $this->assertSame('button', $control->getAttribute('type'), $testid.' sends nothing.');
        }
        $this->assertControlsDisabledNotLeftOut('/admin/notifications/'.self::KEY, [PermissionKey::MessagesNotificationView], function (): void {
            $this->api->answer('GET', self::PATH, 200, self::notification());
        });
    }

    public function test_saving_sends_only_the_version_whose_wording_changed_and_nothing_when_none_did(): void
    {
        $this->holding(PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit);
        $this->api->always('GET', self::PATH, 200, self::notification());
        $this->api->answer('PATCH', self::PATH, 200, self::notification());

        $this->post('/admin/notifications/'.self::KEY.'/wording', [
            'etag' => self::TAG,
            'longVersion' => ['subject' => 'Your membership has ended', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.'],
            'shortVersion' => ['body' => 'Your membership lapsed.'],
        ])->assertRedirect('http://localhost/admin/notifications/'.self::KEY)->assertSessionHas('admin.done', 'The notification was saved.');
        $this->assertSame(['longVersion' => ['subject' => 'Your membership has ended', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.']], $this->onlyCallTo('PATCH', self::PATH)['body']);

        $this->post('/admin/notifications/'.self::KEY.'/wording', [
            'etag' => self::TAG,
            'longVersion' => ['subject' => 'Your membership has lapsed', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.'],
            'shortVersion' => ['body' => 'Your membership lapsed.'],
        ])->assertSessionHas('admin.done', 'Nothing was changed.');
        $this->assertCount(1, $this->api->callsTo('PATCH', self::PATH));
    }

    public function test_the_page_draws_what_it_shows_and_a_change_made_since_by_another_admin_is_not_put_back(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit);
        $this->api->answer('GET', self::PATH, 200, self::notification());
        $page = $this->get('/admin/notifications/'.self::KEY.'/edit')->assertOk();
        $page->assertSee('name="drawn[longVersion][subject]" value="Your membership has lapsed"', false);
        $page->assertSee('name="drawn[shortVersion][body]" value="Your membership lapsed."', false)->assertDontSee('name="drawn[shortVersion][subject]"', false);
        self::assertAnAdminPage($page);
        $this->api->answer('GET', self::PATH, 200, self::notification(['longVersion' => ['subject' => 'Changed by another admin', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.', 'channels' => ['email']]]));
        $this->api->answer('PATCH', self::PATH, 200, self::notification());
        $drawn = [
            'longVersion' => ['subject' => 'Your membership has lapsed', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.'],
            'shortVersion' => ['body' => 'Your membership lapsed.'],
        ];

        $this->post('/admin/notifications/'.self::KEY.'/wording', [
            'etag' => self::TAG,
            ...$drawn,
            'shortVersion' => ['body' => 'Your membership has lapsed: renew it to come back.'],
            'drawn' => $drawn,
        ]);

        $this->assertSame(['shortVersion' => ['body' => 'Your membership has lapsed: renew it to come back.']], $this->onlyCallTo('PATCH', self::PATH)['body']);
    }

    public function test_shared_places_changed_since_by_another_admin_are_not_put_back_and_unshown_places_are_never_sent(): void
    {
        $this->holding(PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit);
        $this->api->answer('GET', self::PATH, 200, self::posted([['pluginId' => 'ChatPluginId0000000001', 'place' => 'placeAddedMeanwhile']]));
        $this->api->answer('GET', self::PATH, 200, self::notification(['sharedPlaces' => [['pluginId' => 'ChatPluginId0000000001', 'place' => 'sampleChannel']]]));
        $this->api->answer('PATCH', self::PATH, 200, self::notification());

        $this->post('/admin/notifications/'.self::KEY.'/wording', [
            'etag' => self::TAG,
            'shortVersion' => ['body' => 'A class was published.'],
            'places' => [['pluginId' => '', 'place' => '']],
            'drawn' => ['shortVersion' => ['body' => 'A class was published.'], 'placeCount' => '0'],
        ])->assertSessionHas('admin.done', 'Nothing was changed.');
        $this->post('/admin/notifications/'.self::KEY.'/wording', [
            'etag' => self::TAG,
            'longVersion' => ['subject' => 'Your membership has ended', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.'],
        ]);

        $this->assertSame(['longVersion' => ['subject' => 'Your membership has ended', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.']], $this->onlyCallTo('PATCH', self::PATH)['body'], 'A form that showed no shared places sends none.');
    }

    public function test_a_notification_told_to_a_shared_place_edits_its_places_and_its_short_version_alone(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit);
        $shared = self::posted([['pluginId' => 'ChatPluginId0000000001', 'place' => 'sampleChannel']]);
        $this->api->always('GET', self::PATH, 200, $shared);

        $this->get('/admin/notifications/'.self::KEY)
            ->assertSee('data-testid="sharedPlaces"', false)
            ->assertSee('Sent by chat channel.')->assertDontSee('Long version')
            ->assertSee('A chat service: sampleChannel');
        $this->get('/admin/notifications/'.self::KEY.'/edit')
            ->assertSee('name="places[0][place]" value="sampleChannel"', false)
            ->assertDontSee('name="places[1][place]"', false)->assertSee('value="add places" formnovalidate data-mh-repeater-add>+ Add channel</button>', false)->assertDontSee('Leave a row empty')
            ->assertSee('name="drawn[placeCount]" value="1"', false)->assertSee('name="drawn[places][0][place]" value="sampleChannel"', false);
        $this->api->answer('PATCH', self::PATH, 200, $shared);

        $this->post('/admin/notifications/'.self::KEY.'/wording', [
            'etag' => self::TAG,
            'shortVersion' => ['body' => 'A class was published.'],
            'places' => [['pluginId' => '', 'place' => ''], ['pluginId' => 'ChatPluginId0000000001', 'place' => 'anotherChannel']],
        ]);
        $this->assertSame(['sharedPlaces' => [['pluginId' => 'ChatPluginId0000000001', 'place' => 'anotherChannel']]], $this->onlyCallTo('PATCH', self::PATH)['body']);
    }

    public function test_with_script_off_add_channel_sends_nothing_and_draws_the_rows_as_typed_with_the_tag_they_were_sent_with(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit);
        $this->api->always('GET', self::PATH, 200, self::posted([['pluginId' => 'ChatPluginId0000000001', 'place' => 'sampleChannel']]));
        $older = '"r00000000000000000000000000000abc"';

        $this->post('/admin/notifications/'.self::KEY.'/wording', ['etag' => $older, 'shortVersion' => ['body' => 'A class was published.'],
            'places' => [['pluginId' => 'ChatPluginId0000000001', 'place' => 'anotherChannel']], 'mhRepeater' => 'add places'])
            ->assertRedirect('http://localhost/admin/notifications/'.self::KEY.'/edit');

        $this->assertSame([], $this->api->callsTo('PATCH', self::PATH), 'Add saves nothing.');
        $page = $this->get('/admin/notifications/'.self::KEY.'/edit')->assertOk()->assertDontSee('data-testid="refusal"', false);
        $page->assertSee('name="places[0][place]" value="anotherChannel"', false)->assertSee('name="places[1][place]" value=""', false);
        $page->assertSee('<input type="hidden" name="etag" value="'.e($older).'">', false);
    }

    public function test_a_refused_wording_is_marked_on_its_field_and_kept_in_the_form(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit);
        $this->api->always('GET', self::PATH, 200, self::notification());
        $this->api->answer('PATCH', self::PATH, 400, self::refusal('malformed', 'The wording needs another look.', ['shortVersion.body' => 'It names a field the notification does not have.']));

        $this->post('/admin/notifications/'.self::KEY.'/wording', [
            'etag' => self::TAG,
            'longVersion' => ['subject' => 'Your membership has lapsed', 'body' => 'Your membership has lapsed.'],
            'shortVersion' => ['body' => 'Hello {unknown}, typed and not saved.'],
        ])->assertRedirect('http://localhost/admin/notifications/'.self::KEY.'/edit');

        $page = $this->get('/admin/notifications/'.self::KEY.'/edit');

        $sent = $this->onlyCallTo('PATCH', self::PATH)['body'];
        $this->assertIsArray($sent);
        $this->assertSame(['longVersion', 'shortVersion'], array_keys($sent), 'Both versions changed, so both are sent.');
        $page->assertSee('The wording needs another look.')->assertSee('It names a field the notification does not have.');
        $page->assertSee('class="form-control is-invalid" id="body1"', false)->assertDontSee('class="form-control is-invalid" id="body0"', false);
        $page->assertSee('Hello {unknown}, typed and not saved.');
    }

    public function test_a_version_the_notification_cannot_take_is_marked_on_its_body(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit);
        $this->api->always('GET', self::PATH, 200, self::notification());
        $this->api->answer('PATCH', self::PATH, 400, self::refusal('malformed', 'The wording needs another look.', ['longVersion' => 'The notification has no long version.']));

        $this->post('/admin/notifications/'.self::KEY.'/wording', ['longVersion' => ['subject' => 'Changed', 'body' => 'Changed.'], 'etag' => self::TAG]);
        $page = $this->get('/admin/notifications/'.self::KEY.'/edit');

        $page->assertSee('class="form-control is-invalid" id="body0"', false)->assertSee('The notification has no long version.');
    }

    public function test_a_refused_shared_place_is_marked_on_its_row_and_its_plugin_is_chosen_by_name(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit, PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView);
        $this->api->always('GET', self::PATH, 200, self::posted([]));
        $this->api->always('GET', '/api/v1/plugins', 200, ['items' => [self::transport()], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->answer('PATCH', self::PATH, 400, self::refusal('malformed', 'A shared place needs another look.', ['sharedPlaces.0.place' => 'There is no such place.']));

        $this->post('/admin/notifications/'.self::KEY.'/wording', [
            'etag' => self::TAG,
            'shortVersion' => ['body' => 'A class was published.'],
            'places' => [['pluginId' => '', 'place' => ''], ['pluginId' => 'ChatPluginId0000000001', 'place' => 'noSuchChannel']],
        ])->assertRedirect('http://localhost/admin/notifications/'.self::KEY.'/edit');
        $page = $this->get('/admin/notifications/'.self::KEY.'/edit');

        $page->assertSee('There is no such place.')->assertSee('class="form-control is-invalid" id="placeName1" name="places[1][place]" value="noSuchChannel"', false);
        $page->assertSee('<option value="ChatPluginId0000000001" selected>Sample chat</option>', false);
        $this->assertSame(['capability' => 'messageTransportInterface', 'limit' => '200'], $this->api->callsTo('GET', '/api/v1/plugins')[0]['query']);
    }

    public function test_saving_asks_for_a_recent_reauthentication_and_finishes_with_the_kept_wording(): void
    {
        $this->holding(PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit);
        $this->api->always('GET', self::PATH, 200, self::notification());
        $this->api->answer('PATCH', self::PATH, 403, self::reauthenticationNeeded());
        $this->reauthenticationAddressAnswered();
        $wording = ['longVersion' => ['subject' => 'Changed', 'body' => 'Changed body.'], 'shortVersion' => ['body' => 'Your membership lapsed.']];

        $this->post('/admin/notifications/'.self::KEY.'/wording', [...$wording, 'etag' => self::TAG])
            ->assertRedirect();
        $body = $this->onlyCallTo('POST', '/api/v1/frontendReauthentications')['body'];
        $this->assertIsArray($body);
        $this->assertSame(['changeNotification', ['notificationKey' => self::KEY]], [$body['operationId'], $body['pathParameters']]);
        $this->api->answer('PATCH', self::PATH, 200, self::notification());

        $this->sendAgainAfterTheReauthentication('POST', '/admin/notifications/'.self::KEY.'/wording')->assertSessionHas('admin.done', 'The notification was saved.');
        $sent = $this->api->callsTo('PATCH', self::PATH)[1]['body'];
        $this->assertIsArray($sent);
        $this->assertSame(['longVersion' => ['subject' => 'Changed', 'body' => 'Changed body.']], $sent);
    }

    public function test_a_preview_sends_the_version_in_the_form_and_shows_what_would_be_sent(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit);
        $this->api->answer('POST', self::PATH.'/preview', 200, ['version' => 'long', 'subject' => 'Unsaved subject', 'body' => 'Hello Sample Person, <b>unsaved</b>.']);

        $this->post('/admin/notifications/'.self::KEY.'/previews', [
            'previewVersion' => 'long',
            'longVersion' => ['subject' => 'Unsaved subject', 'body' => 'Hello {name}, unsaved.'],
            'shortVersion' => ['body' => 'Typed beside it.'],
        ])->assertRedirect('http://localhost/admin/notifications/'.self::KEY.'/edit#preview');
        $this->assertSame(['version' => 'long', 'longVersion' => ['subject' => 'Unsaved subject', 'body' => 'Hello {name}, unsaved.']], $this->onlyCallTo('POST', self::PATH.'/preview')['body']);
        $this->api->answer('GET', self::PATH, 200, self::notification());

        $page = $this->get('/admin/notifications/'.self::KEY.'/edit');

        $page->assertSee('data-testid="preview"', false)->assertSee('Preview of the long version');
        $page->assertSee('Hello Sample Person, &lt;b&gt;unsaved&lt;/b&gt;.', false);
        $page->assertSee('name="longVersion[subject]" value="Unsaved subject"', false)->assertSee('Typed beside it.');
        $this->assertSame([], $this->api->callsTo('PATCH', self::PATH));
    }

    public function test_a_preview_of_the_short_version_sends_its_body_alone(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit);
        $this->api->answer('POST', self::PATH.'/preview', 200, ['version' => 'short', 'body' => 'Lapsed, Sample Person.']);

        $this->post('/admin/notifications/'.self::KEY.'/previews', ['previewVersion' => 'short', 'shortVersion' => ['body' => 'Lapsed, {name}.']]);
        $this->assertSame(['version' => 'short', 'shortVersion' => ['body' => 'Lapsed, {name}.']], $this->onlyCallTo('POST', self::PATH.'/preview')['body']);
        $this->api->answer('GET', self::PATH, 200, self::notification());

        $this->get('/admin/notifications/'.self::KEY.'/edit')->assertSee('Preview of the short version')->assertSee('Lapsed, Sample Person.');
        $this->post('/admin/notifications/'.self::KEY.'/previews', ['previewVersion' => 'chatDirectMessage'])->assertSessionHas('admin.refusal');
        $this->assertCount(1, $this->api->callsTo('POST', self::PATH.'/preview'), 'A version the frontend does not know is not asked for.');
    }

    public function test_a_test_is_sent_with_the_pages_idempotency_key_and_one_that_cannot_be_sent_is_refused(): void
    {
        $this->holding(PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit);
        $this->api->answer('POST', self::PATH.'/sendTest', 202);

        $this->post('/admin/notifications/'.self::KEY.'/tests', ['version' => 'long', 'idempotencyKey' => 'pageKey0'])
            ->assertSessionHas('admin.done', 'A test of the long version was sent to you alone. It is marked as a test.');
        $call = $this->onlyCallTo('POST', self::PATH.'/sendTest');
        $this->assertSame(['version' => 'long'], $call['body']);
        $this->assertSame('pageKey0', $call['headers']['Idempotency-Key'] ?? null);

        $this->api->answer('POST', self::PATH.'/sendTest', 422, self::refusal('noWorkingChannel', 'You have no working chat account to send a test to.'));
        $this->post('/admin/notifications/'.self::KEY.'/tests', ['version' => 'short', 'idempotencyKey' => 'pageKey1'])
            ->assertSessionHas('admin.refusal', ['form' => 'test.short', 'code' => 'noWorkingChannel', 'message' => 'You have no working chat account to send a test to.', 'fields' => []])
            ->assertSessionMissing('admin.done');
        $this->post('/admin/notifications/'.self::KEY.'/tests', ['channel' => 'email', 'idempotencyKey' => 'pageKey2'])->assertSessionHas('admin.refusal');
        $this->assertCount(2, $this->api->callsTo('POST', self::PATH.'/sendTest'), 'A channel is never chosen for a test.');
    }

    public function test_after_a_test_whose_outcome_is_not_known_its_form_carries_the_key_that_was_sent_and_the_others_do_not(): void
    {
        $this->holding(PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit);
        $this->api->always('GET', self::PATH, 200, self::notification());
        $this->api->cutOff('POST', self::PATH.'/sendTest');

        $first = (string) $this->get('/admin/notifications/'.self::KEY)->assertOk()->getContent();
        $this->assertSame(2, preg_match_all('/name="idempotencyKey" value="([0-9a-f]{32})"/', $first, $found), 'Each version\'s test carries a key the page drew.');
        [$long, $short] = $found[1];
        $this->assertNotSame($long, $short);
        $this->from('/admin/notifications/'.self::KEY)->post('/admin/notifications/'.self::KEY.'/tests', ['version' => 'long', 'idempotencyKey' => $long])->assertRedirect('http://localhost/admin/notifications/'.self::KEY);
        $again = (string) $this->get('/admin/notifications/'.self::KEY)->assertOk()->getContent();

        $this->assertStringContainsString('may have gone through', $again);
        $this->assertSame(2, preg_match_all('/name="idempotencyKey" value="([0-9a-f]{32})"/', $again, $drawn));
        $this->assertSame($long, $drawn[1][0], 'The long version\'s test repeats its first sending.');
        $this->assertNotSame($short, $drawn[1][1]);
        $this->assertNotSame($long, $drawn[1][1]);
    }

    public function test_a_test_in_place_redraws_its_card_with_a_new_key_and_says_it_was_sent_and_a_refusal_stands_in_the_card(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit);
        $page = 'http://localhost/admin/notifications/'.self::KEY;
        $this->api->always('GET', self::PATH, 200, self::notification());
        $this->api->answer('POST', self::PATH.'/sendTest', 202);
        $this->api->answer('POST', self::PATH.'/sendTest', 422, self::refusal('noWorkingChannel', 'You have no working chat account to send a test to.'));

        $this->call('POST', '/admin/notifications/'.self::KEY.'/tests', ['version' => 'long', 'idempotencyKey' => 'pageKey0'], [], [], InPlace::pressed(ShowNotification::TEST, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $sent = (string) $this->get($page, InPlace::read(ShowNotification::TEST))->assertOk()->getContent();
        $this->call('POST', '/admin/notifications/'.self::KEY.'/tests', ['version' => 'short', 'idempotencyKey' => 'pageKey1'], [], [], InPlace::pressed(ShowNotification::TEST, $page))
            ->assertRedirect($page);
        $refused = (string) $this->get($page, InPlace::read(ShowNotification::TEST))->assertOk()->getContent();

        $this->assertStringContainsString('data-mh-notice data-testid="done">A test of the long version was sent to you alone. It is marked as a test.</div>', $sent);
        $this->assertStringNotContainsString('pageKey0', InPlace::part($sent, ShowNotification::TEST));
        $this->assertStringContainsString('You have no working chat account to send a test to.', InPlace::part($refused, ShowNotification::TEST));
        $this->assertStringNotContainsString('You have no working chat account', InPlace::part($refused, 'notificationWording'));
        $this->assertCount(2, $this->api->callsTo('POST', self::PATH.'/sendTest'));
    }

    public function test_edit_stands_in_the_head_and_opens_the_one_form_in_the_modal(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationEdit);
        $this->api->always('GET', self::PATH, 200, self::notification());

        $html = (string) $this->get('/admin/notifications/'.self::KEY)->assertOk()->getContent();

        $this->assertStringContainsString('href="http://localhost/admin/notifications/'.self::KEY.'/edit" data-mh-modal data-mh-target="'.ShowNotification::WORDING.'" data-testid="editText">Edit</a>', $html);
        $this->assertStringNotContainsString('data-testid="wordingForm"', $html, 'The page draws the text read-only.');
        $this->assertStringContainsString('data-mh-modal-width="full"', (string) $this->get('/admin/notifications/'.self::KEY.'/edit')->assertOk()->getContent());
    }

    public function test_saving_from_the_modal_draws_a_refusal_in_the_form_and_a_save_redraws_the_text_with_the_notice(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit);
        $page = 'http://localhost/admin/notifications/'.self::KEY;
        $this->api->always('GET', self::PATH, 200, self::notification());
        $this->api->answer('PATCH', self::PATH, 400, self::refusal('malformed', 'The wording needs another look.', ['shortVersion.body' => 'It names a field the notification does not have.']));
        $this->api->answer('PATCH', self::PATH, 200, self::notification());
        $typed = ['shortVersion' => ['body' => 'Hello {unknown}.']];

        $this->call('POST', '/admin/notifications/'.self::KEY.'/wording', [...$typed, 'etag' => self::TAG], [], [], InPlace::fromModal($page))
            ->assertRedirect($page.'/edit');
        $refused = (string) $this->get($page.'/edit')->assertOk()->getContent();
        $this->call('POST', '/admin/notifications/'.self::KEY.'/wording', [...$typed, 'etag' => self::TAG], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $saved = (string) $this->get($page, InPlace::read(ShowNotification::WORDING))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#The wording needs another look\..*data-testid="wordingForm"#s', $refused, 'The refusal stands above the form.');
        $this->assertStringContainsString('class="form-control is-invalid" id="body1"', $refused);
        $this->assertStringContainsString('Hello {unknown}.', $refused);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The notification was saved.</div>', $saved);
        $this->assertStringContainsString('data-testid="wordingRead"', InPlace::part($saved, 'notificationWording'));
    }

    public function test_a_save_goes_with_the_tag_the_form_was_drawn_with_and_a_change_made_since_is_drawn_in_the_form_with_the_notification_as_it_stands(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit);
        $page = 'http://localhost/admin/notifications/'.self::KEY;
        $newer = '"r5b5b5b5b5b5b5b5b5b5b5b5b5b5b5b5b"';
        $since = self::notification(['etag' => $newer, 'shortVersion' => ['body' => 'Changed by another admin.', 'channels' => ['chatDirectMessage']]]);
        $this->api->answer('GET', self::PATH, 200, self::notification());
        $this->api->answer('GET', self::PATH, 200, $since);
        $this->api->answer('PATCH', self::PATH, 412, self::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->always('GET', self::PATH, 200, $since);

        $drawn = (string) $this->get($page.'/edit')->assertOk()->getContent();
        $this->call('POST', '/admin/notifications/'.self::KEY.'/wording', ['etag' => self::TAG, 'shortVersion' => ['body' => 'My words.'], 'drawn' => ['shortVersion' => ['body' => 'Your membership lapsed.']]], [], [], InPlace::fromModal($page))
            ->assertRedirect($page.'/edit');
        $form = (string) $this->get($page.'/edit')->assertOk()->getContent();

        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', $drawn);
        $this->assertSame(self::TAG, $this->api->callsTo('PATCH', self::PATH)[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString('Someone changed this since you opened it. Open it again and make your change there.', $form);
        $this->assertStringContainsString('My words.', $form, 'What was typed is put back.');
        $this->assertStringContainsString('name="drawn[shortVersion][body]" value="Changed by another admin."', $form, 'The form is drawn from the notification as it now stands.');
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', $form, 'The form keeps the tag it was sent with.');
    }

    public function test_a_preview_from_the_modal_draws_the_form_again_with_the_preview_that_scrolls_into_view(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit, PermissionKey::MessagesNotificationEdit);
        $page = 'http://localhost/admin/notifications/'.self::KEY;
        $this->api->always('GET', self::PATH, 200, self::notification());
        $this->api->answer('POST', self::PATH.'/preview', 200, ['version' => 'short', 'body' => 'Lapsed, Sample Person.']);

        $empty = (string) $this->get($page.'/edit')->assertOk()->getContent();
        $this->call('POST', '/admin/notifications/'.self::KEY.'/previews', ['previewVersion' => 'short', 'shortVersion' => ['body' => 'Lapsed, {name}.']], [], [], InPlace::fromModal($page))
            ->assertRedirect($page.'/edit#preview');
        $form = (string) $this->get($page.'/edit')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="preview"', $empty, 'There is no preview before one is asked.');
        $this->assertStringContainsString('data-mh-reveal data-testid="preview"', $form);
        $this->assertStringContainsString('Lapsed, Sample Person.', $form);
        $this->assertStringContainsString('Lapsed, {name}.', $form);
        $this->assertStringContainsString('formaction="http://localhost/admin/notifications/'.self::KEY.'/previews"', $form);
        $this->assertSame([], $this->api->callsTo('PATCH', self::PATH));
    }

    public function test_a_person_who_may_not_manage_is_drawn_the_test_and_edit_disabled_inside_their_parts(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);
        $this->api->answer('GET', self::PATH, 200, self::notification());

        $html = (string) $this->get('/admin/notifications/'.self::KEY)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="'.preg_quote(NoPermission::WORDS, '/').'" data-testid="sendTest-long">/', InPlace::part($html, ShowNotification::TEST));
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="'.preg_quote(NoPermission::WORDS, '/').'" data-testid="editText">/', $html);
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
        return ['etag' => '"r819709b7a4088ef1a743ef8693c266b9"', ...[
            'key' => self::KEY,
            'hook' => 'membership.lapsed',
            'audience' => 'person',
            'roleIds' => [],
            'channels' => ['email', 'chatDirectMessage'],
            'canBeTurnedOff' => false,
            'timing' => 'decentHour',
            'longVersion' => ['subject' => 'Your membership has lapsed', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.', 'channels' => ['email']],
            'shortVersion' => ['body' => 'Your membership lapsed.', 'channels' => ['chatDirectMessage']],
            'sharedPlaces' => [],
        ], ...$overrides];
    }

    /**
     * A notification posted to shared places as `readNotification` answers it: a short version alone.
     *
     * @param  list<array{pluginId: string, place: string}>  $places  Its shared places.
     * @return array<string, mixed>
     */
    private static function posted(array $places): array
    {
        $posted = self::notification(['audience' => 'channel', 'channels' => ['chatChannel'], 'shortVersion' => ['body' => 'A class was published.', 'channels' => ['chatChannel']], 'sharedPlaces' => $places]);
        unset($posted['longVersion']);

        return $posted;
    }

    /**
     * A message transport as `listPlugins` answers it.
     *
     * @return array<string, mixed>
     */
    private static function transport(): array
    {
        return PluginAnswers::withSettings([
            'id' => 'ChatPluginId0000000001',
            'etag' => '"rbbe50cdd49c5c4c46666e0e3aa5e3dcb"',
            'name' => 'Sample chat',
            'capability' => 'messageTransportInterface',
            'interfaceVersion' => '1.0',
            'accessRuleVersion' => null,
            'state' => 'inUse',
            'fits' => true,
            'unfitReason' => null,
            'noDevelopmentMode' => false, 'devMode' => false, 'devModeCredentials' => null,
            'abilities' => [],
            'settings' => [],
            'leastAuthority' => null,
            'incomingWebhookAddress' => null,
            'listensTo' => [],
            'recentFaultCount' => 0,
        ]);
    }
}
