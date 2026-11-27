<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Broadcasts;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Broadcasts\BroadcastWords;
use App\Http\Controllers\Admin\Broadcasts\ShowBroadcast;
use App\Http\Middleware\AnswerModal;
use App\Support\Admin\Lists\ListBar;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The broadcast screens (docs/design.md MSG-4, MSG-5, MSG-7, MSG-8), with the client faked, so nothing is sent
 * anywhere: the list with each status and its sums, filtered by status on the list's bar (ADM-1); a broadcast's page with the actions of
 * each status, each drawn disabled without its permission; the form for a new broadcast and for a change, with
 * the lists and the chat rows, and the lists' field where they cannot be read; Preview and each test,
 * each in place; the window that sends, which says how many each channel reaches from the server's counts
 * and asks when, sends now or at a set time, is sent again after the dialog that confirms it is you, and
 * draws each refusal; Cancel send before and after the start; the results, read again while sending; and
 * Delete with its refusal.
 */
final class BroadcastsScreensTest extends AdminScreenTestCase
{
    private const string BROADCAST = 'BroadcastBroadcastBroadcastBroadcast01';

    private const string API = '/api/v1/broadcasts/'.self::BROADCAST;

    /** The broadcast's version tag, as its reads answer it. */
    private const string TAG = '"r943c7bdb5fd4a29432336e66989c2918"';

    private const string PAGE = '/admin/broadcasts/'.self::BROADCAST;

    private const array ALL = ['messages.broadcast.view', 'messages.broadcast.create', 'messages.broadcast.delete', 'messages.broadcast.edit', 'messages.broadcast.edit', 'messages.broadcast.edit', 'messages.messageTransport.view', 'messages.broadcast.send', 'messages.announcement.create', 'messages.announcement.delete', 'messages.announcement.edit', 'messages.broadcast.cancelSend', 'messages.mailingList.view'];

    public function test_the_list_names_each_broadcast_with_its_status_sender_time_and_sums_and_is_filtered_by_status_on_its_bar(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', '/api/v1/broadcasts', 200, A::list([
            self::broadcast(['id' => A::id('draft'), 'name' => 'Spring open house']),
            self::broadcast(['id' => A::id('scheduled'), 'name' => 'Class news', 'status' => 'scheduled', 'sendAt' => A::MOMENT]),
            self::sending(['id' => A::id('sending'), 'name' => 'Shop closed']),
            self::sending(['id' => A::id('canceled'), 'name' => 'Wrong date', 'status' => 'canceled', 'canceledAt' => A::MOMENT]),
            self::broadcast(['id' => A::id('sent'), 'name' => 'Winter news', 'status' => 'sent', 'sendAt' => A::MOMENT, 'startedAt' => A::MOMENT, 'finishedAt' => A::MOMENT,
                'sendOrderedBy' => A::personSummary('sender', 'Sample Sender'), 'recipientCounts' => null,
                'results' => [self::results('email', 412, delivered: 400), self::results('text', 37, delivered: 30)]]),
        ], 'nextBroadcasts'));
        $this->api->answer('GET', '/api/v1/broadcasts', 200, A::list([]));

        $page = $this->get('/admin/broadcasts');
        $filtered = $this->get('/admin/broadcasts?status=scheduled');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Broadcasts');
        $page->assertSeeInOrder(['Name', 'Status', 'Sent by', 'Send time', 'Recipients', 'Delivered']);
        $page->assertSeeInOrder(['Spring open house', 'Draft', '—', '—', '—', 'Class news', 'Scheduled', '15 Jan 2030', '—', 'Shop closed', 'Sending', 'Sample Sender', '449', '297', 'Wrong date', 'Canceled', 'Winter news', 'Sent', 'Sample Sender', '15 Jan 2030', '449', '430']);
        $page->assertSee('href="http://localhost/admin/broadcasts/'.A::id('draft').'"', false);
        $page->assertSee('href="http://localhost/admin/broadcasts?cursor=nextBroadcasts"', false);
        $page->assertSee('data-mh-target="'.ListBar::TARGET.'"', false);
        $this->assertMatchesRegularExpression('#data-testid="pill-status".*?<summary class="btn mh-btn--soft mh-pill">Status<#s', (string) $page->getContent(), 'Status is on the bar, not set.');
        $page->assertDontSee('data-testid="broadcastChips"', false);
        $filtered->assertSee('>Status: Scheduled<', false);
        $filtered->assertSee('No broadcast is in this list.');
        $this->assertSame(['status' => 'scheduled', 'limit' => '50', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/broadcasts')[1]['query']);
    }

    public function test_new_broadcast_is_drawn_disabled_for_a_person_who_may_only_read_broadcasts(): void
    {
        $this->signInHolding(['messages.broadcast.view']);
        $this->api->answer('GET', '/api/v1/broadcasts', 200, A::list([]));

        $page = $this->get('/admin/broadcasts');

        self::assertControlDisabled($page, 'newBroadcast');
    }

    public function test_a_draft_shows_its_message_whom_it_goes_to_and_the_actions_of_a_draft(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', self::API, 200, self::broadcast(['channels' => ['email', 'text', 'chatChannel'], 'sharedPlaces' => [['pluginId' => A::id('chat'), 'place' => 'C0PLACE01', 'name' => 'announcements', 'state' => 'waiting'], ['pluginId' => A::id('chat'), 'place' => 'C0PLACE02', 'name' => null, 'state' => 'waiting']]]));

        $page = $this->get(self::PAGE);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Spring open house', 'Draft'], false);
        $page->assertSeeInOrder(['Name', 'Spring open house', 'Subject', 'Come see the shop', 'Body', 'Doors open at six &lt;sharp&gt;.', 'Text version', 'Open house tonight at six.'], false);
        $page->assertSeeInOrder(['Mailing lists', 'Members', 'Send by', 'Email, Text, Chat channel', 'Chat channels', 'announcements', 'Waiting', 'C0PLACE02', 'Waiting']);
        $page->assertDontSee('C0PLACE01');
        $page->assertSee('href="http://localhost/admin/mailingLists/'.A::id('members').'"', false);
        $page->assertSee('href="http://localhost'.self::PAGE.'/edit" data-mh-modal data-mh-target="'.ShowBroadcast::CHANGE.'" data-testid="editBroadcast"', false);
        $page->assertSee('href="http://localhost'.self::PAGE.'/send" data-mh-modal data-mh-target="'.ShowBroadcast::SEND.'" data-testid="sendBroadcast"', false);
        $page->assertSee('Send a test email')->assertSee('Send a test text')->assertSee('Delete Spring open house?');
        $page->assertDontSee('data-testid="preview"', false)->assertDontSee('data-testid="results"', false)->assertDontSee('Cancel send');
        $page->assertDontSee('data-mh-read-again', false);
    }

    public function test_each_control_of_a_draft_is_drawn_disabled_for_a_person_who_may_only_read_broadcasts(): void
    {
        $this->signInHolding(['messages.broadcast.view']);
        $this->api->answer('GET', self::API, 200, self::broadcast(['channels' => ['email', 'text']]));

        $actions = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'broadcastActions');

        foreach (['editBroadcast', 'previewBroadcast', 'sendTest-long', 'sendTest-short', 'sendBroadcast', 'removeBroadcast'] as $testid) {
            InPlace::assertDisabledIn($actions, $testid);
        }
        $this->assertControlsDisabledNotLeftOut(self::PAGE, [PermissionKey::MessagesBroadcastView], function (): void {
            $this->api->answer('GET', self::API, 200, self::broadcast(['channels' => ['email', 'text']]));
        });
    }

    public function test_send_and_cancel_send_are_drawn_disabled_for_a_person_who_may_write_broadcasts_but_not_send_them(): void
    {
        $this->signInHolding(['messages.broadcast.view', 'messages.broadcast.create', 'messages.broadcast.delete', 'messages.broadcast.edit', 'messages.broadcast.edit', 'messages.broadcast.edit', 'messages.messageTransport.view']);
        $this->api->answer('GET', self::API, 200, self::broadcast());
        $this->api->answer('GET', self::API, 200, self::broadcast(['status' => 'scheduled', 'sendAt' => '2030-01-20T18:00:00Z']));

        $draft = $this->get(self::PAGE)->assertOk();
        $scheduled = $this->get(self::PAGE)->assertOk();

        self::assertControlDisabled($draft, 'sendBroadcast');
        self::assertControlDisabled($scheduled, 'cancelSend');
        $draft->assertSee('data-testid="editBroadcast">Edit</a>', false)->assertSee('data-testid="sendTest-long">Send a test email</button>', false);
    }

    public function test_a_broadcast_an_announcement_holds_draws_edit_send_cancel_send_and_delete_disabled_and_links_to_the_announcement(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', self::API, 200, self::broadcast(['channels' => ['email'], 'announcementId' => A::id('notice')]));
        $this->api->answer('GET', self::API, 200, self::broadcast(['status' => 'scheduled', 'sendAt' => '2030-01-20T18:00:00Z', 'announcementId' => A::id('notice')]));

        $draft = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'broadcastActions');
        $scheduled = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'broadcastActions');

        foreach (['editBroadcast', 'sendBroadcast', 'removeBroadcast'] as $testid) {
            InPlace::assertDisabledIn($draft, $testid, BroadcastWords::OF_ANNOUNCEMENT);
        }
        InPlace::assertDisabledIn($scheduled, 'cancelSend', BroadcastWords::OF_ANNOUNCEMENT);
        $this->assertStringContainsString('data-testid="previewBroadcast">Preview</button>', $draft, 'Preview stays.');
        $this->assertStringContainsString('data-testid="sendTest-long">Send a test email</button>', $draft, 'The tests stay.');
        foreach ([$draft, $scheduled] as $actions) {
            $this->assertStringContainsString('<a href="http://localhost/admin/announcements/'.A::id('notice').'">Open the announcement</a>', $actions);
        }
    }

    public function test_a_scheduled_broadcast_says_when_and_offers_cancel_send_alone(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', self::API, 200, self::broadcast(['status' => 'scheduled', 'sendAt' => '2030-01-20T18:00:00Z', 'sendOrderedBy' => A::personSummary('sender', 'Sample Sender')]));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSeeInOrder(['Scheduled for', '20 Jan 2030, 18:00'], false);
        $page->assertSee('Cancel this send?')->assertSee('The broadcast goes back to a draft.');
        $page->assertSee('action="http://localhost'.self::PAGE.'/send"', false)->assertSee('data-mh-target="'.ShowBroadcast::SEND.'"', false);
        $page->assertDontSee('data-testid="editBroadcast"', false)->assertDontSee('Send a test')->assertDontSee('data-testid="sendBroadcast"', false)->assertDontSee('Delete Spring');
    }

    public function test_a_sending_broadcast_shows_its_results_read_again_with_the_head_and_the_actions_and_offers_to_stop(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', self::API, 200, self::sending());

        $page = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $results = InPlace::part($page, 'broadcastResults');
        $this->assertStringContainsString('data-mh-read-again="'.ShowBroadcast::READ_AGAIN_SECONDS.'" data-mh-target="'.ShowBroadcast::RESULTS_WITH.'"', $results);
        $this->assertMatchesRegularExpression('#Recipients.*Sent.*Delivered.*Bounced.*Complaints.*Unsubscribed.*Failed#s', $results);
        $this->assertMatchesRegularExpression('#Email</td>\s*<td[^>]*>412</td>\s*<td[^>]*>300</td>\s*<td[^>]*>290</td>\s*<td[^>]*>4</td>\s*<td[^>]*>1</td>\s*<td[^>]*>2</td>\s*<td[^>]*>3</td>#', $results);
        $this->assertMatchesRegularExpression('#Text</td>(\s*<td[^>]*>[^<]*</td>){5}\s*<td[^>]*>—</td>#', $results, 'Unsubscribed is for email alone.');
        $this->assertStringContainsString('Waiting: 139', $results);
        $this->assertStringContainsString('Stop this send?', InPlace::part($page, 'broadcastActions'));
        $this->assertStringContainsString('Those not yet sent to are not sent to.', InPlace::part($page, 'broadcastActions'));
    }

    public function test_the_results_read_again_redraw_the_status_and_stop_once_the_broadcast_is_sent(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', self::API, 200, self::sending());
        $this->api->answer('GET', self::API, 200, self::sending(['status' => 'sent', 'finishedAt' => A::MOMENT, 'results' => [self::results('email', 412, delivered: 400), self::results('text', 37, delivered: 30)]]));

        $this->get(self::PAGE, InPlace::read('broadcastResults'))->assertOk();
        $parts = InPlace::parts((string) $this->get(self::PAGE, InPlace::read('broadcastResults '.ShowBroadcast::RESULTS_WITH))->assertOk()->getContent(), 'broadcastResults '.ShowBroadcast::RESULTS_WITH);

        $this->assertStringNotContainsString('data-mh-read-again', $parts['broadcastResults']);
        $this->assertStringNotContainsString('Waiting:', $parts['broadcastResults']);
        $this->assertStringContainsString('Sent', $parts['broadcastHead']);
        $this->assertStringNotContainsString('Cancel send', $parts['broadcastActions']);
        $this->assertStringContainsString('Sent. It finished', $parts['broadcastActions']);
    }

    public function test_the_new_broadcast_form_offers_the_lists_in_use_with_their_recipients_and_the_chat_rows(): void
    {
        $this->signInHolding([...self::ALL, 'system.plugin.view', 'system.pluginFault.view', 'system.pluginSetting.view']);
        $this->api->answer('GET', '/api/v1/mailingLists', 200, A::list([
            self::mailingList('members', 'Members', 412),
            self::mailingList('retired', 'Old list', 3, ['retiredAt' => A::MOMENT]),
            self::mailingList('imported', 'Imported announcements', 120, ['inCharge' => 'source']),
        ]));
        $this->api->answer('GET', '/api/v1/plugins', 200, A::list([['id' => A::id('chat'), 'etag' => '"re217dd9fb0209f45dab81694c9617a18"', 'name' => 'Sample chat', 'capability' => 'messageTransportInterface', 'sections' => [], 'filesMissing' => false]]));

        $page = $this->get('/admin/broadcasts/new');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['New broadcast', 'Name', 'Send by', 'Email', 'Text', 'Chat channel', 'Subject', 'Body', 'Text version', 'Texts end with Reply STOP to end texts.', 'Mailing lists', 'Members', '412 recipients', 'Imported announcements', 'Managed by the import', 'Chat channels', 'Chat service', 'Sample chat', 'Channel']);
        $page->assertDontSee('Old list');
        $page->assertSee('name="channels[chatChannel]" value="1"', false)->assertSee('data-mh-shown-when="channels[chatChannel]:1"', false);
        $this->assertMatchesRegularExpression('#value="'.A::id('imported').'"[^>]*disabled#', (string) $page->getContent());
        $this->assertMatchesRegularExpression('#name="idempotencyKey" value="[0-9a-f]{32}"#', (string) $page->getContent());
        $this->assertSame(['capability' => 'messageTransportInterface', 'limit' => '200'], $this->api->callsTo('GET', '/api/v1/plugins')[0]['query']);
    }

    public function test_a_new_broadcast_is_sent_whole_with_its_key_and_goes_to_its_page(): void
    {
        $this->signInHolding(self::ALL);
        $list = url('/admin/broadcasts');
        $this->api->answer('POST', '/api/v1/broadcasts', 201, self::broadcast());

        $this->call('POST', '/admin/broadcasts', [
            'name' => 'Spring open house', 'idempotencyKey' => '0123456789abcdef0123456789abcdef',
            'channels' => ['email' => '1', 'chatChannel' => '1'],
            'longVersion' => ['subject' => 'Come see the shop', 'body' => 'Doors open at six.'], 'shortVersion' => ['body' => ''],
            'listsShown' => '1', 'lists' => [A::id('members')],
            'places' => [['pluginId' => A::id('chat'), 'place' => 'announcements'], ['pluginId' => '', 'place' => '']],
        ], [], [], InPlace::fromModal($list))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url(self::PAGE));

        $call = $this->api->callsTo('POST', '/api/v1/broadcasts')[0];
        $this->assertSame([
            'name' => 'Spring open house', 'channels' => ['email', 'chatChannel'],
            'longVersion' => ['subject' => 'Come see the shop', 'body' => 'Doors open at six.'],
            'lists' => [A::id('members')], 'sharedPlaces' => [['pluginId' => A::id('chat'), 'place' => 'announcements']],
        ], $call['body']);
        $this->assertSame('0123456789abcdef0123456789abcdef', $call['headers']['Idempotency-Key'] ?? null);
        $this->assertSame('Spring open house was saved as a draft.', session('admin.done'));
    }

    public function test_after_a_save_whose_outcome_is_not_known_the_new_broadcast_form_draws_the_key_that_was_sent(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', '/api/v1/mailingLists', 200, A::list([]));
        $this->api->answer('POST', '/api/v1/broadcasts', 503, A::refusal('unavailable', 'The member system is busy. Try again in a minute.'));

        $first = (string) $this->get('/admin/broadcasts/new')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', $first, $drawn));
        $key = $drawn[1] ?? '';
        $this->from('/admin/broadcasts/new')->post('/admin/broadcasts', ['name' => 'Spring open house', 'idempotencyKey' => $key]);
        $again = (string) $this->get('/admin/broadcasts/new')->assertOk()->getContent();

        $this->assertStringContainsString('name="idempotencyKey" value="'.$key.'"', $again, 'Pressing again repeats that sending.');
        $this->assertStringContainsString('value="Spring open house"', $again);
    }

    public function test_an_edit_saves_the_broadcast_whole_and_redraws_its_page_in_place(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', self::API, 200, self::broadcast());
        $this->api->answer('GET', self::API, 200, self::broadcast(['name' => 'Summer open house']));
        $this->api->answer('GET', '/api/v1/mailingLists', 200, A::list([self::mailingList('members', 'Members', 412)]));
        $this->api->answer('PATCH', self::API, 200, self::broadcast(['name' => 'Summer open house']));
        $form = $this->get(self::PAGE.'/edit')->assertOk();

        $this->call('PATCH', self::PAGE, ['etag' => self::TAG,
            'name' => 'Summer open house', 'channels' => ['email' => '1'],
            'longVersion' => ['subject' => 'Come see the shop', 'body' => 'Doors open at six.'], 'shortVersion' => ['body' => ''],
            'listsShown' => '1', 'lists' => [A::id('members')],
        ], [], [], InPlace::fromModal(url(self::PAGE)))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url(self::PAGE));
        $parts = InPlace::parts((string) $this->get(self::PAGE, InPlace::read(ShowBroadcast::CHANGE))->assertOk()->getContent(), ShowBroadcast::CHANGE);

        $form->assertSeeInOrder(['Edit Spring open house', 'value="Spring open house"', 'name="channels[email]" value="1" checked', 'Come see the shop', 'Doors open at six &lt;sharp&gt;.', 'Open house tonight at six.'], false);
        $this->assertMatchesRegularExpression('#value="'.A::id('members').'" checked#', (string) $form->getContent());
        $form->assertDontSee('name="idempotencyKey"', false);
        $this->assertSame([
            'name' => 'Summer open house', 'channels' => ['email'],
            'longVersion' => ['subject' => 'Come see the shop', 'body' => 'Doors open at six.'], 'shortVersion' => null,
            'lists' => [A::id('members')], 'sharedPlaces' => [],
        ], $this->api->callsTo('PATCH', self::API)[0]['body']);
        $this->assertStringContainsString('Summer open house', $parts['broadcastHead']);
        $this->assertStringContainsString('Summer open house', $parts['broadcastMessage']);
    }

    public function test_where_the_lists_cannot_be_read_the_field_is_disabled_and_a_change_leaves_them_as_they_are(): void
    {
        $this->signInHolding(['messages.broadcast.view', 'messages.broadcast.create', 'messages.broadcast.delete', 'messages.broadcast.edit', 'messages.broadcast.edit', 'messages.broadcast.edit', 'messages.messageTransport.view']);
        $this->api->answer('GET', self::API, 200, self::broadcast());
        $this->api->answer('PATCH', self::API, 200, self::broadcast());

        $form = $this->get(self::PAGE.'/edit')->assertOk();
        $this->call('PATCH', self::PAGE, ['etag' => self::TAG, 'name' => 'Spring open house', 'channels' => ['email' => '1'], 'longVersion' => ['subject' => 'S', 'body' => 'B']]);

        $form->assertSee('You can\'t see mailing lists.', false);
        $this->assertMatchesRegularExpression('#<fieldset[^>]*data-testid="broadcastLists"[^>]*disabled#', (string) $form->getContent());
        $form->assertDontSee('name="listsShown"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/mailingLists'), 'The lists are not asked of a person whose role does not view them.');
        $body = $this->api->callsTo('PATCH', self::API)[0]['body'];
        $this->assertIsArray($body);
        $this->assertArrayNotHasKey('lists', $body);
    }

    public function test_with_script_off_add_channel_saves_nothing_and_draws_the_form_full_width_with_the_rows_typed_and_one_more(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->fallback('GET', '/api/v1/mailingLists', 200, A::list([]));

        $this->post('/admin/broadcasts', ['name' => 'Spring open house', 'idempotencyKey' => '0123456789abcdef0123456789abcdef', 'channels' => ['chatChannel' => '1'],
            'places' => [['pluginId' => 'SomePlugin', 'place' => 'general']], 'mhRepeater' => 'add places'])->assertRedirect(url('/admin/broadcasts/new'));

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/broadcasts'), 'Add saves nothing.');
        $form = (string) $this->get('/admin/broadcasts/new')->assertOk()->getContent();
        $this->assertStringContainsString('<section class="mh-modal-page mh-modal-page--full"', $form);
        $this->assertStringContainsString('name="places[0][place]" value="general"', $form);
        $this->assertStringContainsString('name="places[1][place]" value=""', $form);
        $this->assertStringContainsString('value="Spring open house"', $form);
        $this->assertStringNotContainsString('Leave a row empty', $form);
    }

    public function test_a_refused_save_marks_the_chat_row_it_came_from_and_keeps_what_was_typed(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('POST', '/api/v1/broadcasts', 422, A::refusal('unknownReference', 'A chat channel is at no chat service.', ['sharedPlaces.0.pluginId' => 'No chat service has this id.']));
        $this->api->answer('GET', '/api/v1/mailingLists', 200, A::list([]));

        $sent = $this->from('/admin/broadcasts/new')->post('/admin/broadcasts', [
            'name' => 'Spring open house', 'idempotencyKey' => '0123456789abcdef0123456789abcdef', 'channels' => ['chatChannel' => '1'],
            'shortVersion' => ['body' => 'Open house tonight.'], 'places' => [['pluginId' => '', 'place' => ''], ['pluginId' => 'NoSuchPlugin', 'place' => 'general']],
        ]);
        $form = $this->get('/admin/broadcasts/new');

        $sent->assertRedirect(url('/admin/broadcasts/new'));
        $form->assertSee('A chat channel is at no chat service.')->assertSee('Open house tonight.');
        $this->assertMatchesRegularExpression('#class="form-control is-invalid" id="broadcastPlacePlugin1" name="places\[1\]\[pluginId\]" value="NoSuchPlugin"#', (string) $form->getContent());
    }

    public function test_preview_redraws_each_channels_message_and_its_count_under_the_message(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', self::API, 200, self::broadcast(['channels' => ['email', 'text']]));
        $this->api->answer('POST', self::API.'/preview', 200, ['messages' => [
            ['channel' => 'email', 'subject' => 'Come see the shop', 'body' => 'Hello Sample Person, doors open at six.', 'recipients' => 412],
            ['channel' => 'text', 'subject' => null, 'body' => 'Open house tonight at six. Reply STOP to end texts.', 'recipients' => 0],
        ]]);

        $this->call('POST', self::PAGE.'/previews', [], [], [], InPlace::pressed(ShowBroadcast::PREVIEW, url(self::PAGE)))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url(self::PAGE).'#preview');
        $parts = InPlace::parts((string) $this->get(self::PAGE, InPlace::read(ShowBroadcast::PREVIEW))->assertOk()->getContent(), ShowBroadcast::PREVIEW);

        $this->assertSame([], $this->api->callsTo('POST', self::API.'/preview')[0]['body'] ?? [], 'The saved versions are previewed.');
        $this->assertMatchesRegularExpression('#Email.*Goes to 412 now.*Come see the shop.*Hello Sample Person, doors open at six\..*Text.*Goes to 0 now.*Reply STOP to end texts\.#s', $parts['broadcastPreview']);
        $this->assertStringContainsString('data-mh-reveal', $parts['broadcastPreview']);
    }

    public function test_each_test_is_sent_to_the_person_alone_with_its_own_key_and_a_refusal_stands_beside_its_press(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', self::API, 200, self::broadcast(['channels' => ['email', 'text']]));
        $this->api->answer('POST', self::API.'/sendTest', 202);
        $this->api->answer('POST', self::API.'/sendTest', 422, A::refusal('noWorkingChannel', 'You have no number that takes texts.'));
        $page = url(self::PAGE);

        $drawn = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->call('POST', self::PAGE.'/tests', ['version' => 'long', 'idempotencyKey' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'], [], [], InPlace::pressed(ShowBroadcast::TEST, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $sent = (string) $this->get(self::PAGE, InPlace::read(ShowBroadcast::TEST))->assertOk()->getContent();
        $this->call('POST', self::PAGE.'/tests', ['version' => 'short', 'idempotencyKey' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'], [], [], InPlace::pressed(ShowBroadcast::TEST, $page))->assertRedirect($page);
        $refused = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowBroadcast::TEST))->assertOk()->getContent(), 'broadcastActions');

        $this->assertSame(2, preg_match_all('/name="idempotencyKey" value="([0-9a-f]{32})"/', $drawn, $keys));
        $this->assertNotSame($keys[1][0], $keys[1][1], 'Each test carries a key of its own.');
        $calls = $this->api->callsTo('POST', self::API.'/sendTest');
        $this->assertSame([['version' => 'long'], ['version' => 'short']], array_column($calls, 'body'), 'No call names another person.');
        $this->assertSame('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', $calls[0]['headers']['Idempotency-Key'] ?? null);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Sent to you.</div>', $sent);
        $this->assertMatchesRegularExpression('#data-testid="sendTest-short">Send a test text</button>\s*</form>\s*<div[^>]*>.*You have no number that takes texts\.#s', $refused, 'The refusal stands beside its press.');
    }

    public function test_the_send_window_says_from_the_servers_counts_how_many_each_channel_reaches(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', self::API, 200, self::broadcast(['channels' => ['email'], 'recipientCounts' => [['channel' => 'email', 'recipients' => 412]]]));
        $this->api->answer('GET', self::API, 200, self::broadcast(['channels' => ['email', 'text'], 'recipientCounts' => [['channel' => 'email', 'recipients' => 412], ['channel' => 'text', 'recipients' => 37]]]));
        $this->api->answer('GET', self::API, 200, self::broadcast(['channels' => ['email', 'text', 'chatChannel'], 'recipientCounts' => [['channel' => 'email', 'recipients' => 0], ['channel' => 'text', 'recipients' => 1], ['channel' => 'chatChannel', 'recipients' => 2]]]));
        $this->api->answer('GET', self::API, 200, self::broadcast(['channels' => ['email'], 'recipientCounts' => null]));

        $reach = [];
        foreach (range(1, 4) as $ignored) {
            $page = $this->get(self::PAGE.'/send')->assertOk();
            preg_match('#data-testid="reach">([^<]*)<#', (string) $page->getContent(), $found);
            $reach[] = $found[1] ?? null;
        }

        $this->assertSame([
            'This broadcast goes to 412 people by email.',
            'This broadcast goes to 412 people by email and 37 by text.',
            'This broadcast goes to nobody by email, 1 person by text and 2 chat channels.',
            'How many people this broadcast goes to could not be counted.',
        ], $reach);
        $page->assertSee('Who it goes to is worked out again when the send starts.')->assertSee('Send now')->assertSee('Schedule');
        $page->assertSeeInOrder(['data-testid="sendFacts"', 'Subject', 'Come see the shop', 'Mailing lists', 'Members', 'Send by', 'Email', 'data-testid="reach"'], false);
        $page->assertSee('data-mh-shown-when="when:now"', false)->assertSee('data-mh-shown-when="when:later"', false);
        $this->assertCount(4, $this->api->callsTo('GET', self::API), 'The window reads the broadcast fresh each time it opens.');
        $this->assertSame([], $this->api->callsTo('POST', self::API.'/send'), 'Opening the window sends nothing.');
    }

    public function test_send_now_sends_no_time_and_a_set_time_sends_its_moment_and_each_closes_into_the_page(): void
    {
        $this->signInHolding(self::ALL, 'America/New_York');
        $page = url(self::PAGE);
        $this->api->answer('POST', self::API.'/send', 202, self::sending());
        $this->api->answer('POST', self::API.'/send', 202, self::broadcast(['status' => 'scheduled', 'sendAt' => '2030-01-20T23:00:00Z']));
        $this->api->answer('GET', self::API, 200, self::sending());

        $this->call('PUT', self::PAGE.'/send', ['etag' => self::TAG, 'when' => 'now'], [], [], InPlace::fromModal($page))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $now = (string) $this->get(self::PAGE, InPlace::read(ShowBroadcast::SEND))->assertOk()->getContent();
        $this->call('PUT', self::PAGE.'/send', ['etag' => self::TAG, 'when' => 'later', 'sendAt' => '2030-01-20T18:00', 'press' => 'later'], [], [], InPlace::fromModal($page))->assertNoContent();
        $later = (string) $this->get(self::PAGE, InPlace::read(ShowBroadcast::SEND))->assertOk()->getContent();

        $this->assertSame([['sendAt' => null], ['sendAt' => '2030-01-20T23:00:00Z']], array_column($this->api->callsTo('POST', self::API.'/send'), 'body'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Sent.</div>', $now);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Scheduled for 20 Jan 2030, 18:00 EST.</div>', $later);
        foreach (explode(' ', ShowBroadcast::SEND) as $part) {
            $this->assertNotSame('', InPlace::part($now, $part));
        }
    }

    public function test_the_send_goes_with_the_tag_its_window_was_drawn_with_and_a_change_since_is_drawn_in_place_from_the_broadcast_as_it_stands(): void
    {
        $this->signInHolding(self::ALL);
        $window = url(self::PAGE.'/send');
        $this->api->answer('GET', self::API, 200, self::broadcast());
        $this->api->answer('POST', self::API.'/send', 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->answer('GET', self::API, 200, self::broadcast(['etag' => '"r0000000000000000000000000000beef"', 'name' => 'Summer open house']));

        $this->get($window)->assertOk()->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
        $this->call('PUT', $window, ['etag' => self::TAG, 'when' => 'now'], [], [], InPlace::fromModal(url(self::PAGE)))->assertRedirect($window);

        $this->assertSame(self::TAG, $this->api->callsTo('POST', self::API.'/send')[0]['headers']['If-Match'] ?? null);
        $again = $this->get($window)->assertOk();
        $again->assertSeeInOrder(['Send Summer open house', 'data-testid="refusal"', 'Someone changed this since you opened it. Open it again and make your change there.'], false);
        $again->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
        $this->assertCount(1, $this->api->callsTo('POST', self::API.'/send'), 'Nothing is sent but the one press.');
    }

    public function test_a_press_that_is_not_the_one_when_asks_for_sends_nothing(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', self::API, 200, self::broadcast());

        $this->from(self::PAGE.'/send')->put(self::PAGE.'/send', ['etag' => self::TAG, 'when' => 'now', 'press' => 'later'])->assertRedirect(url(self::PAGE.'/send'));
        $this->from(self::PAGE.'/send')->put(self::PAGE.'/send', ['etag' => self::TAG, 'when' => 'later', 'sendAt' => '2030-01-20T18:00'])->assertRedirect(url(self::PAGE.'/send'));
        $this->from(self::PAGE.'/send')->put(self::PAGE.'/send', ['etag' => self::TAG, 'when' => 'later', 'sendAt' => '', 'press' => 'later']);
        $window = $this->get(self::PAGE.'/send')->assertOk();

        $this->assertSame([], $this->api->callsTo('POST', self::API.'/send'));
        $window->assertSee('Give the date and time to send it at.');
        $this->assertMatchesRegularExpression('#class="form-control is-invalid" id="send-sendAt"#', (string) $window->getContent());
    }

    public function test_the_send_is_sent_again_after_the_dialog_that_confirms_it_is_you(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', self::API, 200, self::broadcast());

        $again = $this->sendThroughReauthentication('POST', self::API.'/send', 202, self::sending(), url(self::PAGE.'/send'), 'PUT', self::PAGE.'/send',
            ['when' => 'now', 'etag' => self::TAG], 'sendBroadcast', ['broadcastId' => self::BROADCAST]);

        $again->assertRedirect(url(self::PAGE));
        $this->assertSame('Sent.', session('admin.done'));
        $this->assertSame(['sendAt' => null], $this->api->callsTo('POST', self::API.'/send')[1]['body']);
    }

    public function test_schedule_is_sent_again_after_the_dialog_that_confirms_it_is_you_once_with_the_same_fields(): void
    {
        $this->signInHolding(self::ALL, 'America/New_York');
        $this->api->answer('GET', self::API, 200, self::broadcast());

        $again = $this->sendThroughReauthentication('POST', self::API.'/send', 202, self::broadcast(['status' => 'scheduled', 'sendAt' => '2030-01-20T23:00:00Z']), url(self::PAGE.'/send'), 'PUT', self::PAGE.'/send',
            ['when' => 'later', 'sendAt' => '2030-01-20T18:00', 'press' => 'later', 'etag' => self::TAG], 'sendBroadcast', ['broadcastId' => self::BROADCAST]);

        $again->assertRedirect(url(self::PAGE));
        $this->assertSame('Scheduled for 20 Jan 2030, 18:00 EST.', session('admin.done'));
        $this->assertSame([['sendAt' => '2030-01-20T23:00:00Z'], ['sendAt' => '2030-01-20T23:00:00Z']], array_column($this->api->callsTo('POST', self::API.'/send'), 'body'), 'Refused once for the dialog, then sent once as it was typed.');
    }

    public function test_enter_in_the_date_field_takes_the_press_when_asks_for_and_a_mismatch_is_refused_before_any_call(): void
    {
        $this->signInHolding(self::ALL, 'America/New_York');
        $this->api->answer('GET', self::API, 200, self::broadcast());
        $this->api->answer('POST', self::API.'/send', 202, self::broadcast(['status' => 'scheduled', 'sendAt' => '2030-01-20T23:00:00Z']));

        $window = (string) $this->get(self::PAGE.'/send')->assertOk()->getContent();
        // Enter in a field presses the form's first submit button, which is Schedule.
        $this->assertMatchesRegularExpression('#data-testid="schedule">Schedule</button>\s*<button type="submit" class="btn btn-primary" data-mh-shown-when="when:now">Send now</button>#', $window);
        $this->from(self::PAGE.'/send')->put(self::PAGE.'/send', ['etag' => self::TAG, 'when' => 'now', 'sendAt' => '2030-01-20T18:00', 'press' => 'later'])->assertRedirect(url(self::PAGE.'/send'));
        $this->assertSame([], $this->api->callsTo('POST', self::API.'/send'), 'A mismatch is refused before any call.');
        $this->from(self::PAGE.'/send')->put(self::PAGE.'/send', ['etag' => self::TAG, 'when' => 'later', 'sendAt' => '2030-01-20T18:00', 'press' => 'later'])->assertRedirect(url(self::PAGE));

        $this->assertSame([['sendAt' => '2030-01-20T23:00:00Z']], array_column($this->api->callsTo('POST', self::API.'/send'), 'body'));
    }

    public function test_each_refusal_of_the_send_is_drawn_in_the_window_in_the_servers_words(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', self::API, 200, self::broadcast());
        $refusals = [
            [409, A::refusal('alreadySent', 'This broadcast has already been sent.')],
            [403, A::refusal('permissionMissing', 'You can\'t send to the list Members.', [], 'messages.broadcast.send')],
            [400, A::refusal('malformed', 'The broadcast cannot be sent as it is.', ['sendAt' => 'This time has passed.', 'longVersion' => 'An email carries the long version: write it first.'])],
            [422, A::refusal('inChargeElsewhere', 'The list Imported is still kept in the system the import brings it from.')],
            [422, A::refusal('settingsNeeded', 'An email to a mailing list needs settings that are not set yet. Set them first.', ['organization.postalAddress' => 'The postal address is empty.'])],
            [422, A::refusal('noWorkingChannel', 'No plugin sends texts.')],
        ];
        foreach ($refusals as [$status, $refusal]) {
            $this->api->answer('POST', self::API.'/send', $status, $refusal);
        }

        $drawn = [];
        foreach ($refusals as [$status, $refusal]) {
            $this->from(self::PAGE.'/send')->put(self::PAGE.'/send', ['etag' => self::TAG, 'when' => 'later', 'sendAt' => '2030-01-20T18:00', 'press' => 'later'])->assertRedirect(url(self::PAGE.'/send'));
            $drawn[] = (string) $this->get(self::PAGE.'/send')->assertOk()->getContent();
        }

        foreach ($refusals as $index => [$status, $refusal]) {
            $this->assertMatchesRegularExpression('#data-mh-modal-refusal.*'.preg_quote(htmlspecialchars($refusal['error']['message'], ENT_QUOTES), '#').'#s', $drawn[$index]);
        }
        $this->assertStringContainsString('The postal address is empty.', $drawn[4]);
        $this->assertMatchesRegularExpression('#class="form-control is-invalid" id="send-sendAt"[^>]*value="2030-01-20T18:00"#', $drawn[2]);
        $this->assertCount(6, $this->api->callsTo('POST', self::API.'/send'));
    }

    public function test_cancel_send_before_the_start_makes_a_draft_and_after_it_stops_the_send(): void
    {
        $this->signInHolding(self::ALL);
        $page = url(self::PAGE);
        $this->api->answer('POST', self::API.'/cancelSend', 200, self::broadcast());
        $this->api->answer('POST', self::API.'/cancelSend', 200, self::sending(['status' => 'canceled', 'canceledAt' => A::MOMENT]));
        $this->api->answer('POST', self::API.'/cancelSend', 409, A::refusal('alreadySent', 'This send has finished.'));
        $this->api->answer('GET', self::API, 200, self::sending(['status' => 'canceled', 'canceledAt' => A::MOMENT]));

        $this->call('DELETE', self::PAGE.'/send', ['etag' => self::TAG], [], [], InPlace::pressed(ShowBroadcast::SEND, $page))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $draft = session('admin.done');
        $this->call('DELETE', self::PAGE.'/send', ['etag' => self::TAG], [], [], InPlace::pressed(ShowBroadcast::SEND, $page))->assertNoContent();
        $stopped = (string) $this->get(self::PAGE, InPlace::read(ShowBroadcast::SEND))->assertOk()->getContent();
        $this->call('DELETE', self::PAGE.'/send', ['etag' => self::TAG], [], [], InPlace::pressed(ShowBroadcast::SEND, $page))->assertRedirect($page);

        $this->assertSame('The send was canceled. The broadcast is a draft again.', $draft);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The send was stopped.</div>', $stopped);
        $this->assertStringContainsString('Canceled', InPlace::part($stopped, 'broadcastHead'));
        $this->assertSame('This send has finished.', session('admin.refusal')['message'] ?? null);
    }

    public function test_delete_goes_back_to_the_list_and_a_refusal_stands_beside_it(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('DELETE', self::API, 204);
        $this->api->answer('DELETE', self::API, 409, A::refusal('alreadySent', 'A broadcast with a test on record is kept.'));
        $this->api->answer('GET', self::API, 200, self::broadcast());

        $this->delete(self::PAGE, ['etag' => self::TAG])->assertRedirect(url('/admin/broadcasts'))->assertSessionHas('admin.done', 'Deleted.');
        $this->from(self::PAGE)->delete(self::PAGE, ['etag' => self::TAG])->assertRedirect(url(self::PAGE));
        $actions = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'broadcastActions');

        $this->assertMatchesRegularExpression('#data-testid="removeBroadcast".*A broadcast with a test on record is kept\.#s', $actions);
    }

    /**
     * A broadcast as readBroadcast answers it: a draft by email to one list, with both versions written.
     *
     * @param  array<string, mixed>  $fields  Fields to change.
     * @return array<string, mixed>
     */
    private static function broadcast(array $fields = []): array
    {
        return [
            'id' => self::BROADCAST,
            'etag' => '"r943c7bdb5fd4a29432336e66989c2918"', 'name' => 'Spring open house', 'status' => 'draft', 'channels' => ['email'],
            'longVersion' => ['subject' => 'Come see the shop', 'body' => 'Doors open at six <sharp>.'], 'shortVersion' => ['body' => 'Open house tonight at six.'],
            'lists' => [['id' => A::id('members'), 'etag' => '"r470e8e2fa7f2d88e2b7dfebafcb2011d"', 'name' => 'Members']], 'sharedPlaces' => [],
            'sendAt' => null, 'sendOrderedBy' => null, 'startedAt' => null, 'finishedAt' => null, 'canceledAt' => null,
            'results' => [], 'createdAt' => A::MOMENT, 'recipientCounts' => [['channel' => 'email', 'recipients' => 412]], 'announcementId' => null,
            ...$fields,
        ];
    }

    /**
     * A broadcast that is sending by email and by text, with some of each still waiting.
     *
     * @param  array<string, mixed>  $fields  Fields to change.
     * @return array<string, mixed>
     */
    private static function sending(array $fields = []): array
    {
        return self::broadcast([
            'status' => 'sending', 'channels' => ['email', 'text'], 'sendAt' => A::MOMENT, 'startedAt' => A::MOMENT, 'recipientCounts' => null,
            'sendOrderedBy' => A::personSummary('sender', 'Sample Sender'),
            'results' => [
                ['channel' => 'email', 'recipients' => 412, 'waiting' => 109, 'sent' => 300, 'delivered' => 290, 'bounced' => 4, 'complained' => 1, 'failed' => 3, 'unsubscribed' => 2],
                ['channel' => 'text', 'recipients' => 37, 'waiting' => 30, 'sent' => 7, 'delivered' => 7, 'bounced' => 0, 'complained' => 0, 'failed' => 0, 'unsubscribed' => null],
            ],
            ...$fields,
        ]);
    }

    /**
     * One channel's results of a send that finished.
     *
     * @param  string  $channel  The channel.
     * @param  int  $recipients  How many it went to.
     * @param  int  $delivered  How many it reached.
     * @return array<string, mixed>
     */
    private static function results(string $channel, int $recipients, int $delivered): array
    {
        return ['channel' => $channel, 'recipients' => $recipients, 'waiting' => 0, 'sent' => $recipients, 'delivered' => $delivered, 'bounced' => 0, 'complained' => 0, 'failed' => 0,
            'unsubscribed' => $channel === 'email' ? 0 : null];
    }

    /**
     * A mailing list as listMailingLists answers it: subscribed, in this system's charge.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $name  Its name.
     * @param  int  $size  Its recipients.
     * @param  array<string, mixed>  $fields  Fields to change.
     * @return array<string, mixed>
     */
    private static function mailingList(string $word, string $name, int $size, array $fields = []): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r0a283d7eafd57568596add29f6308802"', 'name' => $name, 'description' => 'A list.', 'takesSignUps' => false, 'type' => 'subscribed', 'openToPublic' => false,
            'inCharge' => 'system', 'size' => $size, 'createdAt' => A::MOMENT, ...$fields,
        ];
    }
}
