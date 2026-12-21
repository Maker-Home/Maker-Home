<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Notifications;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Notifications\ShowNotification;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\NotificationGroupSwitch;
use App\Support\Kit\NoPermission;
use Dom\HTMLDocument;
use Tests\Feature\Admin\IntegrationScreenTestCase;
use Tests\Support\DefaultButton;
use Tests\Support\InPlace;
use Tests\Support\PluginAnswers;

/**
 * A notification's page, which is its form (docs/design.md NTF-1, MSG-8, SLK-5, D201, ADM-1, D317): the catalogue
 * leads to each with its address and the page steps through it by key (readNotificationNeighbors); the page draws
 * its long and its short version with the channels that carry each, and its chat channels, open as fields, and
 * what it is as text; the head's Save sends only what changed, with the notification's tag, through the
 * reauthentication it asks, and nothing for a form sent as drawn; a refusal keeps what was typed; Preview in More
 * sends the text in the form and only shows; a test in More sends the saved text with the page's idempotency key,
 * once; the head says whether it is on for the organization, and More holds Enable or Disable, sent in place
 * with the tag, but for one always sent; and without the permissions the fields, Save, each Preview, each test
 * and the switch are disabled with the kit's words. No test here sends anything: the API is scripted.
 */
final class NotificationPageTest extends IntegrationScreenTestCase
{
    /** The version tag of the notification as {@see notification()} gives it, which the form drawn from it sends back. */
    private const string TAG = '"r819709b7a4088ef1a743ef8693c266b9"';

    private const string KEY = 'membershipLapsed';

    private const string PATH = '/api/v1/notifications/'.self::KEY;

    private const string PAGE = 'http://localhost/admin/notifications/'.self::KEY;

    /** The list's address, as a row's link carries it. */
    private const string FROM = 'from=%2Fadmin%2Fnotifications';

    /** Everything a person who runs the notifications holds. */
    private const array ADMIN = [PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationEdit];

    public function test_the_catalogue_leads_to_each_notification_with_its_address_and_the_page_steps_through_it_by_key(): void
    {
        $this->holding(...self::ADMIN);
        $this->api->respond('GET', '/api/v1/notifications', 200, ['items' => [self::notification(['key' => 'events.weeklySummary']), self::notification(), self::notification(['key' => 'security.passwordChanged'])], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->always('GET', '/api/v1/notifications', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->always('GET', self::PATH, 200, self::notification());
        $this->api->respond('GET', self::PATH.'/neighbors', 200, [
            'etag' => '"r5e3a163a961535d1bce369dbf44b351d"',
            'previous' => ['id' => 'events.weeklySummary', 'etag' => '"r03f4a0144b079cfb7598764456e29694"', 'name' => 'events.weeklySummary'],
            'next' => ['id' => 'security.passwordChanged', 'etag' => '"r03f4a0144b079cfb7598764456e29694"', 'name' => 'security.passwordChanged'],
            'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ]);

        $list = (string) $this->get('/admin/notifications')->assertOk()->getContent();
        $page = $this->get('/admin/notifications/'.self::KEY.'?'.self::FROM)->assertOk();

        $this->assertStringContainsString('<a href="http://localhost/admin/notifications/'.self::KEY.'?'.self::FROM.'">Membership lapsed</a>', $list, 'A row leads to the page with the list\'s address.');
        self::assertAnAdminPage($page);
        $html = (string) $page->getContent();
        $head = InPlace::part($html, ShowNotification::HEAD);
        $this->assertStringContainsString('href="http://localhost/admin/notifications/events.weeklySummary?'.self::FROM.'" rel="prev"', $head);
        $this->assertStringContainsString('href="http://localhost/admin/notifications/security.passwordChanged?'.self::FROM.'" rel="next"', $head);
        $this->assertStringContainsString('2 of 3', $head);
        $this->assertStringContainsString('data-mh-record-form="'.ShowNotification::FORM_ID.'"', $head);
        $this->assertStringContainsString('href="#notificationTextSection"', $head);
        $this->assertStringContainsString('href="#notificationAboutSection"', $head);
        $form = InPlace::part($html, ShowNotification::FORM_PART);
        $this->assertStringContainsString('action="'.self::PAGE.'?'.self::FROM.'" data-mh-target="'.ShowNotification::DETAILS.'"', $form, 'Save keeps where the page was opened from.');
        $this->assertStringContainsString('<input type="hidden" name="from" value="/admin/notifications">', $form, 'It carries it across the dialog that confirms it is you.');
        $this->assertStringNotContainsString('name="_method"', $form, 'Save is a POST, so a Preview of the same form is one too.');
        $page->assertDontSee('/edit"', false)->assertDontSee('data-testid="editText"', false)->assertDontSee('data-mh-modal-body', false);
        $this->assertCount(1, $this->api->callsTo('GET', self::PATH.'/neighbors'));
    }

    public function test_opened_from_elsewhere_back_alone_leads_there_and_an_address_off_the_admin_screens_is_not_followed(): void
    {
        $this->holding(...self::ADMIN);
        $this->api->always('GET', self::PATH, 200, self::notification());

        $this->from('http://localhost/admin/task-lists')->get('/admin/notifications/'.self::KEY)->assertRedirect(self::PAGE.'?from=%2Fadmin%2Ftask-lists');
        $foreign = InPlace::part((string) $this->get('/admin/notifications/'.self::KEY.'?from=https%3A%2F%2Felsewhere.example.org%2F')->assertOk()->getContent(), ShowNotification::HEAD);

        $this->assertStringContainsString('href="http://localhost/admin/notifications" title="Back to Notifications"', $foreign);
        $this->assertStringNotContainsString('elsewhere.example.org/"', $foreign, 'An address off the admin screens is never a way back.');
        $this->assertSame([], $this->api->callsTo('GET', self::PATH.'/neighbors'), 'No list opened the page, so no neighbors are read.');
    }

    public function test_the_page_draws_each_version_open_with_the_channels_that_carry_it_and_what_it_is_as_text(): void
    {
        $this->holding(...self::ADMIN);
        $this->api->always('GET', self::PATH, 200, self::notification(['hook' => null]));

        $response = $this->get('/admin/notifications/'.self::KEY)->assertOk();

        $response->assertSee('<title>Membership lapsed', false)->assertSee('Membership lapsed</h1>', false);
        $response->assertSeeInOrder(['Long version', 'Sent by email.', 'Subject', 'Message', 'Short version', 'Sent by chat direct message.', 'What it is', 'Group', 'Membership and account', 'Sent when', '<dd class="col-sm-7">—</dd>', 'Key', '<code>'.self::KEY.'</code>'], false);
        $response->assertSee('name="longVersion[subject]" value="Your membership has lapsed"', false)->assertDontSee('name="shortVersion[subject]"', false);
        $response->assertSee('name="drawn[longVersion][subject]" value="Your membership has lapsed"', false);
        $response->assertSee('name="drawn[shortVersion][body]" value="Your membership lapsed."', false)->assertDontSee('name="drawn[shortVersion][subject]"', false);
        $response->assertDontSee('data-testid="destinations"', false)->assertDontSee('name="channel"', false);
        $this->assertSame(1, substr_count((string) $response->getContent(), '>'.self::KEY.'<'), 'The key is shown once, as the name it is found by.');
        $this->assertStringNotContainsString('mh-record-section__title', (string) $response->getContent(), 'Each section is its card, with no second heading.');
    }

    public function test_a_notification_by_email_alone_draws_the_long_version_alone_and_an_unknown_channel_is_named_as_its_text(): void
    {
        $this->holding(...self::ADMIN);
        $emailOnly = self::notification(['channels' => ['email']]);
        unset($emailOnly['shortVersion']);
        $this->api->respond('GET', self::PATH, 200, $emailOnly);
        $this->api->respondWithAValueAdded('GET', '/api/v1/notifications/security.passwordChanged', 200, self::notification([
            'key' => 'security.passwordChanged',
            'channels' => ['email', 'chatDirectMessage', 'pager'],
            'shortVersion' => ['body' => 'Your membership lapsed.', 'channels' => ['chatDirectMessage', 'pager']],
        ]));

        $alone = $this->get('/admin/notifications/'.self::KEY)->assertOk();
        $unknown = $this->get('/admin/notifications/security.passwordChanged')->assertOk();

        $alone->assertSee('Long version')->assertDontSee('Short version')->assertDontSee('name="shortVersion[body]"', false)->assertDontSee('Send a test of the short version');
        $unknown->assertSee('Email, Chat direct message, pager')->assertSee('Sent by chat direct message and pager.');
    }

    public function test_save_sends_only_the_version_whose_wording_changed_with_the_tag_and_a_form_sent_as_drawn_sends_nothing(): void
    {
        $this->holding(...self::ADMIN);
        $this->api->always('GET', self::PATH, 200, self::notification());
        $this->api->respond('PATCH', self::PATH, 200, self::notification());

        $drawn = self::sentAsDrawn((string) $this->get('/admin/notifications/'.self::KEY)->assertOk()->getContent());
        // An address off the admin screens posted as where the page was opened from is never gone to: it is passed on only as a query value.
        $this->post('/admin/notifications/'.self::KEY, [...$drawn, 'from' => 'https://elsewhere.example.org/'])
            ->assertRedirect(self::PAGE.'?from=https%3A%2F%2Felsewhere.example.org%2F')->assertSessionHas('admin.done', 'Nothing changed');
        $this->assertSame([], $this->api->callsTo('PATCH', self::PATH));

        $this->post('/admin/notifications/'.self::KEY, [...$drawn, 'longVersion' => ['subject' => 'Your membership has ended', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.']])
            ->assertRedirect(self::PAGE)->assertSessionHas('admin.done', 'Notification saved');
        $call = $this->onlyCallTo('PATCH', self::PATH);
        $this->assertSame(['longVersion' => ['subject' => 'Your membership has ended', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.']], $call['body']);
        $this->assertSame(self::TAG, $call['headers']['If-Match'] ?? null);
    }

    public function test_a_change_made_since_by_another_admin_is_not_put_back_and_places_not_shown_are_never_sent(): void
    {
        $this->holding(...self::ADMIN);
        $this->api->respond('GET', self::PATH, 200, self::notification(['longVersion' => ['subject' => 'Changed by another admin', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.', 'channels' => ['email']]]));
        $this->api->respond('GET', self::PATH, 200, self::posted([['pluginId' => 'ChatPlug', 'destination' => 'placeAddedMeanwhile']]));
        $this->api->respond('GET', self::PATH, 200, self::notification(['destinations' => [['pluginId' => 'ChatPlug', 'destination' => 'sampleChannel']]]));
        $this->api->respond('PATCH', self::PATH, 200, self::notification());
        $drawn = ['longVersion' => ['subject' => 'Your membership has lapsed', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.'], 'shortVersion' => ['body' => 'Your membership lapsed.']];

        $this->post('/admin/notifications/'.self::KEY, ['etag' => self::TAG, ...$drawn, 'shortVersion' => ['body' => 'Your membership has lapsed: renew it to come back.'], 'drawn' => $drawn]);
        $this->post('/admin/notifications/'.self::KEY, ['etag' => self::TAG, 'shortVersion' => ['body' => 'A class was published.'], 'drawn' => ['shortVersion' => ['body' => 'A class was published.'], 'placeCount' => '0']])
            ->assertSessionHas('admin.done', 'Nothing changed');
        $this->post('/admin/notifications/'.self::KEY, ['etag' => self::TAG, 'longVersion' => ['subject' => 'Your membership has ended', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.']]);

        $calls = $this->api->callsTo('PATCH', self::PATH);
        $this->assertCount(2, $calls);
        $this->assertSame(['shortVersion' => ['body' => 'Your membership has lapsed: renew it to come back.']], $calls[0]['body'], 'What another admin changed is not sent back.');
        $this->assertSame(['longVersion' => ['subject' => 'Your membership has ended', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.']], $calls[1]['body'], 'A form that showed no destinations sends none.');
    }

    public function test_a_notification_told_to_a_chat_channel_draws_its_places_and_its_short_version_alone(): void
    {
        $this->holding(...self::ADMIN);
        $shared = self::posted([['pluginId' => 'ChatPlug', 'destination' => 'sampleChannel']]);
        $this->api->always('GET', self::PATH, 200, $shared);
        $this->api->respond('PATCH', self::PATH, 200, $shared);

        $page = $this->get('/admin/notifications/'.self::KEY)->assertOk();
        $this->post('/admin/notifications/'.self::KEY, [
            'etag' => self::TAG,
            'shortVersion' => ['body' => 'A class was published.'],
            'destinations' => [['pluginId' => '', 'destination' => ''], ['pluginId' => 'ChatPlug', 'destination' => 'anotherChannel']],
        ]);

        $page->assertSee('data-testid="destinations"', false)->assertSee('href="#notificationPlacesSection"', false)->assertSee('Sent by chat channel.')->assertDontSee('Long version');
        $page->assertSee('name="destinations[0][destination]" value="sampleChannel"', false)->assertDontSee('name="destinations[1][destination]"', false);
        $page->assertSee('value="add destinations" formnovalidate data-mh-repeater-add>+ Add channel</button>', false);
        $page->assertSee('name="drawn[placeCount]" value="1"', false)->assertSee('name="drawn[destinations][0][destination]" value="sampleChannel"', false);
        $this->assertSame(['destinations' => [['pluginId' => 'ChatPlug', 'destination' => 'anotherChannel']]], $this->onlyCallTo('PATCH', self::PATH)['body']);
    }

    public function test_a_form_left_with_no_channel_sends_the_list_empty(): void
    {
        $this->holding(...self::ADMIN);
        $this->api->always('GET', self::PATH, 200, self::posted([['pluginId' => 'ChatPlug', 'destination' => 'sampleChannel']]));
        $this->api->respond('PATCH', self::PATH, 200, self::posted([]));

        $this->post('/admin/notifications/'.self::KEY, ['etag' => self::TAG, 'shortVersion' => ['body' => 'A class was published.'],
            'drawn' => ['shortVersion' => ['body' => 'A class was published.'], 'placeCount' => '1', 'destinations' => [['pluginId' => 'ChatPlug', 'destination' => 'sampleChannel']]]]);

        $this->assertSame(['destinations' => []], $this->onlyCallTo('PATCH', self::PATH)['body']);
    }

    public function test_with_script_off_add_channel_sends_nothing_and_draws_the_rows_as_typed_with_the_tag_they_were_sent_with(): void
    {
        $this->holding(...self::ADMIN);
        $this->api->always('GET', self::PATH, 200, self::posted([['pluginId' => 'ChatPlug', 'destination' => 'sampleChannel']]));
        $older = '"r00000000000000000000000000000abc"';

        $this->post('/admin/notifications/'.self::KEY, ['etag' => $older, 'shortVersion' => ['body' => 'A class was published.'],
            'destinations' => [['pluginId' => 'ChatPlug', 'destination' => 'anotherChannel']], 'mhRepeater' => 'add destinations'])
            ->assertRedirect(self::PAGE);

        $this->assertSame([], $this->api->callsTo('PATCH', self::PATH), 'Add saves nothing.');
        $page = $this->get('/admin/notifications/'.self::KEY)->assertOk()->assertDontSee('data-testid="refusal"', false);
        $page->assertSee('name="destinations[0][destination]" value="anotherChannel"', false)->assertSee('name="destinations[1][destination]" value=""', false);
        $page->assertSee('<input type="hidden" name="etag" value="'.e($older).'">', false);
    }

    public function test_a_refusal_is_marked_on_its_field_or_row_with_what_was_typed(): void
    {
        $this->holding(...[...self::ADMIN, PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView]);
        $this->api->respond('GET', self::PATH, 200, self::notification());
        $this->api->respond('GET', self::PATH, 200, self::notification());
        $this->api->respond('GET', self::PATH, 200, self::notification());
        $this->api->respond('GET', self::PATH, 200, self::notification());
        $this->api->always('GET', self::PATH, 200, self::posted([]));
        $this->api->always('GET', '/api/v1/plugins', 200, ['items' => [self::transport()], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->respond('PATCH', self::PATH, 400, self::refusal('invalidArgument', 'The wording needs another look.', ['shortVersion.body' => 'It names a field the notification does not have.']));
        $this->api->respond('PATCH', self::PATH, 400, self::refusal('invalidArgument', 'The wording needs another look.', ['longVersion' => 'The notification has no long version.']));
        $this->api->respond('PATCH', self::PATH, 400, self::refusal('invalidArgument', 'A destination needs another look.', ['destinations.0.destination' => 'There is no such destination.']));

        $this->post('/admin/notifications/'.self::KEY, ['etag' => self::TAG, 'longVersion' => ['subject' => 'Your membership has lapsed', 'body' => 'Your membership has lapsed.'], 'shortVersion' => ['body' => 'Hello {unknown}, typed and not saved.']])
            ->assertRedirect(self::PAGE);
        $body = $this->get('/admin/notifications/'.self::KEY);
        $this->post('/admin/notifications/'.self::KEY, ['longVersion' => ['subject' => 'Changed', 'body' => 'Changed.'], 'etag' => self::TAG]);
        $long = $this->get('/admin/notifications/'.self::KEY);
        $this->post('/admin/notifications/'.self::KEY, ['etag' => self::TAG, 'shortVersion' => ['body' => 'A class was published.'], 'destinations' => [['pluginId' => '', 'destination' => ''], ['pluginId' => 'ChatPlug', 'destination' => 'noSuchChannel']]]);
        $destination = $this->get('/admin/notifications/'.self::KEY);

        $this->assertSame(['longVersion', 'shortVersion'], array_keys((array) $this->api->callsTo('PATCH', self::PATH)[0]['body']), 'Both versions changed, so both are sent.');
        $body->assertSee('The wording needs another look.')->assertSee('It names a field the notification does not have.')->assertSee('Hello {unknown}, typed and not saved.');
        $body->assertSee('class="form-control is-invalid" id="body1"', false)->assertDontSee('class="form-control is-invalid" id="body0"', false);
        $long->assertSee('class="form-control is-invalid" id="body0"', false)->assertSee('The notification has no long version.');
        $destination->assertSee('There is no such destination.')->assertSee('class="form-control is-invalid" id="placeName1" name="destinations[1][destination]" value="noSuchChannel"', false);
        $destination->assertSee('<option value="ChatPlug" selected>Sample chat</option>', false);
    }

    public function test_save_goes_through_the_dialog_that_confirms_it_is_you_and_its_cancel_puts_what_was_typed_back(): void
    {
        $this->holding(...self::ADMIN);
        $this->api->always('GET', self::PATH, 200, self::notification());
        $this->api->respond('PATCH', self::PATH, 403, self::reauthenticationNeeded());
        $this->api->respond('PATCH', self::PATH, 403, self::reauthenticationNeeded());
        $this->api->respond('PATCH', self::PATH, 200, self::notification());
        $this->reauthenticationAddressAnswered();
        $this->reauthenticationAddressAnswered();
        $wording = ['longVersion' => ['subject' => 'Changed', 'body' => 'Changed body.'], 'shortVersion' => ['body' => 'Your membership lapsed.']];

        $this->neighborsAnswered();
        // A browser sends the page's own address, with the list's, as the Referer of its Save.
        $this->from(self::PAGE.'?'.self::FROM)->post('/admin/notifications/'.self::KEY, [...$wording, 'etag' => self::TAG, 'from' => '/admin/notifications'])->assertRedirect(self::PAGE.'?'.self::FROM);
        $this->get('/confirm/cancel?state='.urlencode($this->askedState()))->assertRedirect(self::PAGE.'?'.self::FROM);
        $typedBack = (string) $this->get('/admin/notifications/'.self::KEY.'?'.self::FROM)->assertOk()->getContent();
        $this->from(self::PAGE.'?'.self::FROM)->post('/admin/notifications/'.self::KEY, [...$wording, 'etag' => self::TAG, 'from' => '/admin/notifications']);
        $body = $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body'];
        $this->sendAgainAfterTheReauthentication('POST', '/admin/notifications/'.self::KEY)->assertRedirect(self::PAGE.'?'.self::FROM)->assertSessionHas('admin.done', 'Notification saved');

        $this->assertStringContainsString('value="Changed"', $typedBack, 'Cancel puts what was typed back.');
        $this->assertIsArray($body);
        $this->assertSame(['changeNotification', ['notificationKey' => self::KEY]], [$body['operationId'], $body['pathParameters']]);
        $sent = $this->api->callsTo('PATCH', self::PATH);
        $this->assertCount(3, $sent, 'Refused twice for the dialog, then sent once.');
        $this->assertSame(['longVersion' => ['subject' => 'Changed', 'body' => 'Changed body.']], $sent[2]['body']);
    }

    public function test_save_in_place_redraws_the_head_and_the_form_and_a_change_made_since_comes_back_with_what_was_typed(): void
    {
        $this->holding(...self::ADMIN);
        $newer = '"r5b5b5b5b5b5b5b5b5b5b5b5b5b5b5b5b"';
        $since = self::notification(['etag' => $newer, 'shortVersion' => ['body' => 'Changed by another admin.', 'channels' => ['chatDirectMessage']]]);
        $this->api->respond('GET', self::PATH, 200, self::notification());
        $this->api->respond('GET', self::PATH, 200, $since);
        $this->api->always('GET', self::PATH, 200, $since);
        $this->api->respond('PATCH', self::PATH, 412, self::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->respond('PATCH', self::PATH, 200, $since);

        $drawn = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->call('POST', '/admin/notifications/'.self::KEY, ['etag' => self::TAG, 'shortVersion' => ['body' => 'My words.'], 'drawn' => ['shortVersion' => ['body' => 'Your membership lapsed.']]], [], [], InPlace::pressed(ShowNotification::DETAILS, self::PAGE))
            ->assertRedirect(self::PAGE);
        $refused = InPlace::parts((string) $this->get(self::PAGE, InPlace::read(ShowNotification::DETAILS))->assertOk()->getContent(), ShowNotification::DETAILS);
        $this->call('POST', '/admin/notifications/'.self::KEY, ['etag' => $newer, 'shortVersion' => ['body' => 'My words.'], 'drawn' => ['shortVersion' => ['body' => 'Changed by another admin.']]], [], [], InPlace::pressed(ShowNotification::DETAILS, self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PAGE);
        $saved = (string) $this->get(self::PAGE, InPlace::read(ShowNotification::DETAILS))->assertOk()->getContent();

        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', $drawn);
        $this->assertSame(self::TAG, $this->api->callsTo('PATCH', self::PATH)[0]['headers']['If-Match'] ?? null);
        $form = $refused[ShowNotification::FORM_PART];
        $this->assertStringContainsString('Someone changed this since you opened it. Open it again and make your change there.', $form);
        $this->assertStringContainsString('My words.', $form, 'What was typed is put back.');
        $this->assertMatchesRegularExpression('#name="drawn\[shortVersion\]\[body\]" value="Changed by another admin\."#', $form, 'The form is drawn from the notification as it now stands.');
        $this->assertStringContainsString('data-mh-record-changed', $refused[ShowNotification::HEAD]);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Notification saved</div>', $saved);
    }

    public function test_preview_is_in_more_sends_the_text_in_the_form_and_draws_what_would_be_sent_after_the_form(): void
    {
        $this->holding(...self::ADMIN);
        $this->api->always('GET', self::PATH, 200, self::notification());
        $this->api->respond('POST', self::PATH.'/preview', 200, ['version' => 'long', 'subject' => 'Unsaved subject', 'body' => 'Hello Sample Person, <b>unsaved</b>.']);
        $this->api->respond('POST', self::PATH.'/preview', 200, ['version' => 'short', 'body' => 'Lapsed, Sample Person.']);

        $this->neighborsAnswered();
        $empty = (string) $this->get(self::PAGE.'?'.self::FROM)->assertOk()->getContent();
        $this->post('/admin/notifications/'.self::KEY.'/previews?'.self::FROM, ['previewVersion' => 'long', 'longVersion' => ['subject' => 'Unsaved subject', 'body' => 'Hello {name}, unsaved.'], 'shortVersion' => ['body' => 'Typed beside it.']])
            ->assertRedirect(self::PAGE.'?'.self::FROM.'#notificationPreviewSection');
        $long = $this->get(self::PAGE)->assertOk();
        $this->call('POST', '/admin/notifications/'.self::KEY.'/previews', ['previewVersion' => 'short', 'shortVersion' => ['body' => 'Lapsed, {name}.']], [], [], InPlace::pressed(ShowNotification::PREVIEW_PARTS, self::PAGE))
            ->assertRedirect(self::PAGE.'#notificationPreviewSection');
        $short = InPlace::parts((string) $this->get(self::PAGE, InPlace::read(ShowNotification::PREVIEW_PARTS))->assertOk()->getContent(), ShowNotification::PREVIEW_PARTS);
        $this->post('/admin/notifications/'.self::KEY.'/previews', ['previewVersion' => 'chatDirectMessage'])->assertSessionHas('admin.refusal');

        $head = InPlace::part($empty, ShowNotification::HEAD);
        $this->assertStringContainsString('Preview uses the text in the form', $head);
        $this->assertMatchesRegularExpression('#<button type="submit" class="dropdown-item" data-mh-target="'.ShowNotification::PREVIEW_PARTS.'" form="'.ShowNotification::FORM_ID.'" formaction="'.preg_quote(self::PAGE.'/previews?'.self::FROM, '#').'" data-mh-shows-only(="")? data-testid="preview-long" name="previewVersion" value="long">Preview the long version#', $head, 'Preview sends the page\'s form, as typed, to its own address, and only shows.');
        $this->assertSame('saveOnEnter', DefaultButton::of($empty, ShowNotification::FORM_ID)?->getAttribute('data-testid'), 'Enter in a field of the form, the long version\'s Subject among them, presses Save\'s twin, which stands before every Preview.');
        $this->assertStringNotContainsString('data-testid="preview"', $empty, 'There is no preview before one is asked.');
        $calls = $this->api->callsTo('POST', self::PATH.'/preview');
        $this->assertSame(['version' => 'long', 'longVersion' => ['subject' => 'Unsaved subject', 'body' => 'Hello {name}, unsaved.']], $calls[0]['body']);
        $this->assertSame(['version' => 'short', 'shortVersion' => ['body' => 'Lapsed, {name}.']], $calls[1]['body']);
        $this->assertCount(2, $calls, 'A version the frontend does not know is not asked for.');
        $long->assertSee('data-mh-reveal', false)->assertSee('data-testid="preview"', false)->assertSee('Preview of the long version')->assertSee('Hello Sample Person, &lt;b&gt;unsaved&lt;/b&gt;.', false);
        $long->assertSee('name="longVersion[subject]" value="Unsaved subject"', false)->assertSee('Typed beside it.');
        $this->assertStringContainsString('Lapsed, Sample Person.', $short['notificationPreview']);
        $this->assertStringContainsString('href="#notificationPreviewSection"', $short[ShowNotification::HEAD]);
        $this->assertSame([], $this->api->callsTo('PATCH', self::PATH));
    }

    public function test_a_test_is_in_more_with_the_pages_idempotency_key_and_says_it_uses_the_saved_text(): void
    {
        $this->holding(...self::ADMIN);
        $this->api->always('GET', self::PATH, 200, self::notification());
        $this->api->respond('POST', self::PATH.'/sendTest', 202);
        $this->api->respond('POST', self::PATH.'/sendTest', 422, self::refusal('channelUnsupported', 'You have no working chat account to send a test to.'));

        $this->neighborsAnswered();
        $head = InPlace::part((string) $this->get(self::PAGE.'?'.self::FROM)->assertOk()->getContent(), ShowNotification::HEAD);
        $this->call('POST', '/admin/notifications/'.self::KEY.'/tests?'.self::FROM, ['version' => 'long', 'idempotencyKey' => 'pageKey0'], [], [], InPlace::pressed(ShowNotification::TEST, self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PAGE.'?'.self::FROM);
        $sent = (string) $this->get(self::PAGE, InPlace::read(ShowNotification::TEST))->assertOk()->getContent();
        $this->post('/admin/notifications/'.self::KEY.'/tests', ['version' => 'short', 'idempotencyKey' => 'pageKey1'])
            ->assertSessionHas('admin.refusal', ['form' => 'test.short', 'code' => 'channelUnsupported', 'message' => 'You have no working chat account to send a test to.', 'fields' => []])
            ->assertSessionMissing('admin.done');
        $refused = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->post('/admin/notifications/'.self::KEY.'/tests', ['channel' => 'email', 'idempotencyKey' => 'pageKey2'])->assertSessionHas('admin.refusal');

        $this->assertStringContainsString('A test uses the saved text', $head);
        $this->assertStringContainsString('action="'.self::PAGE.'/tests?'.self::FROM.'" data-mh-target="'.ShowNotification::TEST.'"', $head);
        $calls = $this->api->callsTo('POST', self::PATH.'/sendTest');
        $this->assertSame(['version' => 'long'], $calls[0]['body']);
        $this->assertSame('pageKey0', $calls[0]['headers']['Idempotency-Key'] ?? null);
        $this->assertCount(2, $calls, 'A channel is never chosen for a test.');
        $this->assertStringContainsString('data-mh-notice data-testid="done">Test sent</div>', $sent);
        $this->assertStringNotContainsString('pageKey0', InPlace::part($sent, ShowNotification::TEST), 'The head is drawn with a new key.');
        $this->assertStringContainsString('You have no working chat account to send a test to.', $refused);
    }

    public function test_after_a_test_whose_outcome_is_not_known_its_form_carries_the_key_that_was_sent_and_the_others_do_not(): void
    {
        $this->holding(...self::ADMIN);
        $this->api->always('GET', self::PATH, 200, self::notification());
        $this->api->cutOff('POST', self::PATH.'/sendTest');

        $first = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertSame(2, preg_match_all('/name="idempotencyKey" value="([0-9a-f]{32})"/', $first, $found), 'Each version\'s test carries a key the page drew.');
        [$long, $short] = $found[1];
        $this->assertNotSame($long, $short);
        $this->from(self::PAGE)->post('/admin/notifications/'.self::KEY.'/tests', ['version' => 'long', 'idempotencyKey' => $long])->assertRedirect(self::PAGE);
        $again = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringContainsString('may have gone through', $again);
        $this->assertSame(2, preg_match_all('/name="idempotencyKey" value="([0-9a-f]{32})"/', $again, $drawn));
        $this->assertSame($long, $drawn[1][0], 'The long version\'s test repeats its first sending.');
        $this->assertNotSame($short, $drawn[1][1]);
        $this->assertNotSame($long, $drawn[1][1]);
    }

    public function test_without_the_permissions_the_fields_save_each_preview_and_each_test_are_disabled_with_the_kits_words(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);
        $this->api->always('GET', self::PATH, 200, self::notification());

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('form#'.ShowNotification::FORM_ID.' fieldset[disabled]'), 'The text is drawn in a disabled form.');
        $this->assertStringContainsString('Your membership has lapsed', $html);
        foreach (['save', 'sendTest-long', 'sendTest-short', 'preview-long', 'preview-short'] as $testid) {
            $control = $page->querySelector('[data-testid="'.$testid.'"]');
            $this->assertNotNull($control, $testid.' is drawn.');
            $this->assertSame('BUTTON', $control->tagName);
            $this->assertTrue($control->hasAttribute('disabled'), $testid.' is disabled.');
            $this->assertSame(NoPermission::WORDS, $control->getAttribute('title'));
            $this->assertSame('button', $control->getAttribute('type'), $testid.' sends nothing.');
        }
        $this->assertStringContainsString(NoPermission::WORDS, InPlace::part($html, ShowNotification::FORM_PART));
        // Discard applies only once a field changes, so the kit draws none where the person may change nothing.
        $this->assertControlsDisabledNotLeftOut('/admin/notifications/'.self::KEY, [PermissionKey::MessagesNotificationView], function (): void {
            $this->api->respond('GET', self::PATH, 200, self::notification());
        }, ['discard', 'discardItem']);
        $switch = $page->querySelector('[data-testid="switchOnForm"]');
        $this->assertNotNull($switch, 'Enable is drawn.');
        $this->assertTrue($switch->hasAttribute('disabled'), 'Enable is disabled.');
        $this->assertSame(NoPermission::WORDS, $switch->getAttribute('title'));
    }

    public function test_the_head_says_whether_it_is_on_off_or_always_sent_and_more_holds_the_switch_that_applies(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationEnable, PermissionKey::MessagesNotificationDisable);
        $this->api->respond('GET', self::PATH, 200, self::notification());
        $this->api->respond('GET', self::PATH, 200, self::notification(['enabled' => true]));
        $this->api->respond('GET', self::PATH, 200, self::notification(['enabled' => true, 'alwaysEnabled' => true]));

        $off = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowNotification::HEAD);
        $on = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowNotification::HEAD);
        $always = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowNotification::HEAD);

        $this->assertMatchesRegularExpression('#Membership lapsed</h1>.*data-testid="notificationState">'.preg_quote(NotificationGroupSwitch::OFF_PAGE_LINE, '#').'</span>#s', $off);
        $this->assertStringContainsString('action="'.self::PAGE.'/enable" data-mh-target="'.ShowNotification::DETAILS.'" data-testid="switchOnForm"', $off);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', $off, 'Enable carries the notification\'s tag as it was read.');
        $this->assertStringNotContainsString('switchOffForm', $off);
        $this->assertMatchesRegularExpression('#data-testid="notificationState">On</span>#', $on);
        $this->assertStringContainsString(self::PAGE.'/disable', $on);
        $this->assertStringNotContainsString('data-testid="switchOnForm"', $on);
        $this->assertMatchesRegularExpression('#data-testid="notificationState">'.preg_quote(NotificationGroupSwitch::ALWAYS_PAGE_LINE, '#').'</span>#', $always);
        $this->assertStringNotContainsString('switchO', $always, 'One always enabled has no switch.');
    }

    public function test_enable_and_disable_send_the_tag_in_place_and_redraw_the_head_and_the_form(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationEnable, PermissionKey::MessagesNotificationDisable);
        $this->api->respond('POST', self::PATH.'/enable', 200, self::notification(['enabled' => true]));
        $this->api->respond('POST', self::PATH.'/disable', 200, self::notification());

        $this->call('POST', '/admin/notifications/'.self::KEY.'/enable', ['etag' => self::TAG], [], [], InPlace::pressed(ShowNotification::DETAILS, self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PAGE);
        $this->post('/admin/notifications/'.self::KEY.'/disable?'.self::FROM, ['etag' => self::TAG])->assertRedirect(self::PAGE.'?'.self::FROM);

        $this->assertSame(self::TAG, $this->api->callsTo('POST', self::PATH.'/enable')[0]['headers']['If-Match'] ?? null);
        $this->assertSame(self::TAG, $this->api->callsTo('POST', self::PATH.'/disable')[0]['headers']['If-Match'] ?? null);
    }

    public function test_a_notification_the_api_does_not_find_is_its_refusal(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);
        $this->api->respond('GET', self::PATH, 404, self::refusal('notFound', 'There is no such notification.'));

        $this->get('/admin/notifications/'.self::KEY)->assertNotFound()->assertSee('There is no such notification.');
        $this->assertSame([], $this->api->callsTo('GET', self::PATH.'/neighbors'));
        $this->assertNull(session(Reauthentications::SESSION_KEY));
    }

    /**
     * The notification's destination in the catalogue, as readNotificationNeighbors answers it, for every read.
     */
    private function neighborsAnswered(): void
    {
        $this->api->always('GET', self::PATH.'/neighbors', 200, ['etag' => '"r5e3a163a961535d1bce369dbf44b351d"', 'previous' => null, 'next' => null, 'place' => 1, 'totalSize' => 1, 'totalSizeIsMore' => false, 'inList' => true]);
    }

    /**
     * A notification as `readNotification` answers it.
     *
     * @param  array<string, mixed>  $overrides  Fields to change.
     * @return array<string, mixed>
     */
    private static function notification(array $overrides = []): array
    {
        return ['etag' => self::TAG, ...[
            'key' => self::KEY,
            'hook' => 'membership.lapsed',
            'audience' => 'person',
            'group' => 'membershipAndAccount',
            'roleIds' => [],
            'channels' => ['email', 'chatDirectMessage'],
            'canBeTurnedOff' => false,
            'timing' => 'decentHour',
            'longVersion' => ['subject' => 'Your membership has lapsed', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.', 'channels' => ['email']],
            'shortVersion' => ['body' => 'Your membership lapsed.', 'channels' => ['chatDirectMessage']],
            'destinations' => [],
            'enabled' => false,
        ], ...$overrides];
    }

    /**
     * A notification posted to destinations as `readNotification` answers it: a short version alone.
     *
     * @param  list<array{pluginId: string, destination: string}>  $destinations  Its destinations.
     * @return array<string, mixed>
     */
    private static function posted(array $destinations): array
    {
        $posted = self::notification(['audience' => 'channel', 'channels' => ['chatChannel'], 'shortVersion' => ['body' => 'A class was published.', 'channels' => ['chatChannel']], 'destinations' => $destinations]);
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
            'id' => 'ChatPlug',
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
            'incomingWebhookUrl' => null,
            'listensTo' => [],
            'recentFaultCount' => 0,
        ]);
    }

    /**
     * What a browser sends of the page's form as it is drawn: every control that is not disabled, a box only
     * where it is ticked, a text area's line breaks as two characters, by name, as the server reads it.
     *
     * @param  string  $html  The page.
     * @return array<array-key, mixed>
     */
    private static function sentAsDrawn(string $html): array
    {
        $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementById(ShowNotification::FORM_ID);
        self::assertNotNull($form, 'The page draws its form.');
        $pairs = [];
        foreach ($form->querySelectorAll('input[name], select[name], textarea[name]') as $control) {
            $type = strtolower((string) $control->getAttribute('type'));
            if ($control->hasAttribute('disabled') || $control->closest('fieldset[disabled]') !== null || in_array($type, ['file', 'submit', 'button'], true)
                || (in_array($type, ['checkbox', 'radio'], true) && ! $control->hasAttribute('checked'))) {
                continue;
            }
            $value = match (strtolower($control->tagName)) {
                'textarea' => str_replace("\n", "\r\n", (string) $control->textContent),
                'select' => ($control->querySelector('option[selected]') ?? $control->querySelector('option'))?->getAttribute('value') ?? '',
                default => $control->getAttribute('value') ?? '',
            };
            $pairs[] = rawurlencode((string) $control->getAttribute('name')).'='.rawurlencode((string) $value);
        }
        parse_str(implode('&', $pairs), $sent);

        return $sent;
    }
}
