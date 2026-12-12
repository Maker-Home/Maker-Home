<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Broadcasts;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Broadcasts\BroadcastWords;
use App\Http\Controllers\Admin\Broadcasts\ShowBroadcast;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use App\Support\Admin\Lists\ListBar;
use App\Support\Admin\Lists\ListUrl;
use App\Support\Kit\NoPermission;
use Dom\HTMLDocument;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The broadcast screens (docs/design.md MSG-4, MSG-5, MSG-7, MSG-8, ADM-1), with the client faked, so nothing is
 * sent anywhere: the list with each status and its sums, filtered by status on the list's bar, its rows leading
 * to the pages with the list's address; a broadcast's page, which is its form while it is a draft, under the
 * record head, stepping through the list, with the acts of each status in More or where Save would stand, each
 * drawn disabled without its permission, and its fields drawn disabled where its status or an announcement rules
 * them out; New broadcast, a page with its key; Save, which writes the draft whole with its tag and nothing else,
 * a form sent unchanged, the lists' field where they cannot be read, and the chat rows with script off; Preview
 * and each test of the saved text, each with its key; the window that sends, which says how many each channel
 * reaches from the server's counts and asks when, sends now or at a set time, is sent again after the dialog
 * that confirms it is you, keeping where the page was opened from, and draws each refusal; Cancel send before and
 * after the start; the results while sending, as read; and Delete back to the list, with its refusal.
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
        $this->api->respond('GET', '/api/v1/broadcasts', 200, A::list([
            self::broadcast(['id' => A::id('draft'), 'name' => 'Spring open house']),
            self::broadcast(['id' => A::id('scheduled'), 'name' => 'Class news', 'status' => 'scheduled', 'sendAt' => A::MOMENT]),
            self::sending(['id' => A::id('sending'), 'name' => 'Shop closed']),
            self::sending(['id' => A::id('canceled'), 'name' => 'Wrong date', 'status' => 'canceled', 'canceledAt' => A::MOMENT]),
            self::broadcast(['id' => A::id('sent'), 'name' => 'Winter news', 'status' => 'sent', 'sendAt' => A::MOMENT, 'startedAt' => A::MOMENT, 'finishedAt' => A::MOMENT,
                'sendOrderedBy' => A::personSummary('sender', 'Sample Sender'), 'recipientCounts' => null,
                'results' => [self::results('email', 412, delivered: 400), self::results('text', 37, delivered: 30)]]),
        ], 'nextBroadcasts'));
        $this->api->respond('GET', '/api/v1/broadcasts', 200, A::list([]));

        $page = $this->get('/admin/broadcasts');
        $filtered = $this->get('/admin/broadcasts?status=scheduled');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Broadcasts');
        $page->assertSeeInOrder(['Name', 'Status', 'Sent by', 'Send time', 'Recipients', 'Delivered']);
        $page->assertSeeInOrder(['Spring open house', 'Draft', '—', '—', '—', 'Class news', 'Scheduled', '15 Jan 2030', '—', 'Shop closed', 'Sending', 'Sample Sender', '449', '297', 'Wrong date', 'Canceled', 'Winter news', 'Sent', 'Sample Sender', '15 Jan 2030', '449', '430']);
        $page->assertSee('href="http://localhost/admin/broadcasts/'.A::id('draft').'?'.ListUrl::FIELD.'=%2Fadmin%2Fbroadcasts"', false);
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
        $this->api->respond('GET', '/api/v1/broadcasts', 200, A::list([]));

        self::assertControlDisabled($this->get('/admin/broadcasts'), 'newBroadcast');
        $page = (string) $this->get('/admin/broadcasts/new')->assertOk()->getContent();

        InPlace::assertDisabledIn(InPlace::part($page, 'broadcastNewHead'), 'save');
        $this->assertStringContainsString('<fieldset disabled class="mh-record__fields">', $page, 'The fields are drawn disabled.');
        $this->assertStringContainsString('data-testid="broadcastNoPermission">'.NoPermission::WORDS.'</div>', $page);
    }

    public function test_a_draft_is_its_form_under_the_head_with_preview_the_tests_send_and_delete_in_more(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->respond('GET', self::API, 200, self::broadcast(['channels' => ['email', 'text', 'chatChannel'], 'destinations' => [['pluginId' => A::id('chat'), 'destination' => 'C0PLACE01', 'name' => 'announcements', 'state' => 'waiting']]]));
        $this->api->respond('GET', '/api/v1/mailingLists', 200, A::list([self::mailingList('members', 'Members', 412), self::mailingList('makers', 'Makers', 40)]));

        $page = $this->get(self::PAGE);
        $html = (string) $page->getContent();

        self::assertAdminPage($page);
        $head = InPlace::part($html, 'broadcastHead');
        $this->assertMatchesRegularExpression('#Spring open house.*data-testid="status">Draft<#s', $head);
        $this->assertMatchesRegularExpression('#href="\#broadcastMessageSection"[^>]*>Message<.*href="\#broadcastSendToSection"[^>]*>Send to<#s', $head);
        $this->assertStringContainsString('href="http://localhost/admin/broadcasts" title="Back to Broadcasts" data-testid="back"', $head);
        $this->assertStringContainsString('form="broadcastForm"', $head);
        $this->assertMatchesRegularExpression('#These use the saved text.*data-testid="previewBroadcast">Preview<.*data-testid="sendTest-long">Send a test email<.*data-testid="sendTest-short">Send a test text<.*data-testid="sendBroadcast">Send<.*Delete Spring open house\?#s', $head, 'More holds the acts, under the words that the previews and tests use the saved text.');
        $this->assertStringContainsString('href="http://localhost'.self::PAGE.'/send" data-mh-modal="" data-mh-target="'.ShowBroadcast::SEND.'"', $head, 'Send opens its window and names the part that holds the form.');
        $this->assertSame(2, preg_match_all('#action="http://localhost'.self::PAGE.'/tests" data-mh-target="'.ShowBroadcast::SEND.'"#', $head), 'Each test names the parts Send names, so the page asks first over changes not saved.');
        $form = InPlace::part($html, 'broadcastDetails');
        $this->assertMatchesRegularExpression('#<form id="broadcastForm"[^>]*action="http://localhost'.self::PAGE.'"[^>]*data-mh-target="'.ShowBroadcast::SAVE.'"#', $form);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', $form);
        $this->assertMatchesRegularExpression('#value="Spring open house".*name="channels\[email\]" value="1" checked.*name="channels\[text\]" value="1" checked.*Come see the shop.*Doors open at six &lt;sharp&gt;\..*Open house tonight at six\.#s', $form);
        $this->assertMatchesRegularExpression('#value="'.A::id('members').'" checked#', $form);
        $this->assertDoesNotMatchRegularExpression('#value="'.A::id('makers').'" checked#', $form);
        $this->assertStringContainsString('name="destinations[0][destination]" value="C0PLACE01"', $form);
        $this->assertStringNotContainsString('disabled class="mh-record__fields"', $form, 'A draft\'s fields are open.');
        $page->assertDontSee('data-testid="editBroadcast"', false)->assertDontSee('data-testid="preview"', false)->assertDontSee('data-testid="results"', false)->assertDontSee('Cancel send');
        $page->assertDontSee('data-mh-read-again', false);
    }

    public function test_each_control_of_a_draft_is_drawn_disabled_for_a_person_who_may_only_read_broadcasts(): void
    {
        $this->signInHolding(['messages.broadcast.view']);
        $this->api->respond('GET', self::API, 200, self::broadcast(['channels' => ['email', 'text']]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $head = InPlace::part($html, 'broadcastHead');
        foreach (['save', 'previewBroadcast', 'sendTest-long', 'sendTest-short', 'sendBroadcast', 'removeBroadcast'] as $testid) {
            InPlace::assertDisabledIn($head, $testid);
        }
        $this->assertStringContainsString('<fieldset disabled class="mh-record__fields" data-testid="broadcastFields">', $html);
        $this->assertStringContainsString('data-testid="broadcastFieldsOff">'.NoPermission::WORDS.'</div>', $html);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/mailingLists'), 'What the fields choose from is read only where they are open.');
        $this->assertControlsDisabledNotLeftOut(self::PAGE, [PermissionKey::MessagesBroadcastView], function (): void {
            $this->api->respond('GET', self::API, 200, self::broadcast(['channels' => ['email', 'text']]));
            $this->api->fallback('GET', '/api/v1/mailingLists', 200, A::list([]));
            $this->api->fallback('GET', '/api/v1/plugins', 200, A::list([]));
        }, ['discard', 'discardItem']);
    }

    public function test_send_and_cancel_send_are_drawn_disabled_for_a_person_who_may_write_broadcasts_but_not_send_them(): void
    {
        $this->signInHolding(['messages.broadcast.view', 'messages.broadcast.create', 'messages.broadcast.delete', 'messages.broadcast.edit', 'messages.broadcast.edit', 'messages.broadcast.edit', 'messages.messageTransport.view']);
        $this->api->respond('GET', self::API, 200, self::broadcast());
        $this->api->respond('GET', self::API, 200, self::broadcast(['status' => 'scheduled', 'sendAt' => '2030-01-20T18:00:00Z']));

        $draft = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'broadcastHead');
        $scheduled = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'broadcastHead');

        InPlace::assertDisabledIn($draft, 'sendBroadcast');
        InPlace::assertDisabledIn($scheduled, 'cancelSend');
        $this->assertStringContainsString('title="Only you get it. It is marked as a test." data-testid="sendTest-long">Send a test email</button>', $draft);
        $this->assertMatchesRegularExpression('#<button[^>]*data-testid="save">Save</button>#', $draft);
    }

    public function test_a_broadcast_an_announcement_holds_draws_its_fields_disabled_with_no_save_send_cancel_send_and_delete_disabled_and_links_to_the_announcement(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->respond('GET', self::API, 200, self::broadcast(['channels' => ['email'], 'announcementId' => A::id('notice')]));
        $this->api->respond('GET', self::API, 200, self::broadcast(['status' => 'scheduled', 'sendAt' => '2030-01-20T18:00:00Z', 'announcementId' => A::id('notice')]));

        $draft = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $scheduled = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $head = InPlace::part($draft, 'broadcastHead');
        foreach (['sendBroadcast', 'removeBroadcast'] as $testid) {
            InPlace::assertDisabledIn($head, $testid, BroadcastWords::OF_ANNOUNCEMENT);
        }
        $this->assertStringNotContainsString('data-testid="save"', $head, 'An announcement\'s broadcast is changed through the announcement.');
        $this->assertStringContainsString('<fieldset disabled class="mh-record__fields" data-testid="broadcastFields">', $draft);
        $this->assertStringContainsString('data-testid="broadcastFieldsOff">'.BroadcastWords::OF_ANNOUNCEMENT.'</div>', $draft);
        InPlace::assertDisabledIn(InPlace::part($scheduled, 'broadcastHead'), 'cancelSend', BroadcastWords::OF_ANNOUNCEMENT);
        $this->assertStringContainsString('data-mh-shows-only="" data-testid="previewBroadcast">Preview</button>', $head, 'Preview stays, a press that only shows.');
        $this->assertStringContainsString('>Send a test email</button>', $head, 'The tests stay.');
        foreach ([$draft, $scheduled] as $page) {
            $this->assertStringContainsString('<a href="http://localhost/admin/announcements/'.A::id('notice').'" data-testid="broadcastAnnouncement">Open the announcement</a>', InPlace::part($page, 'broadcastHead'));
        }
    }

    public function test_a_scheduled_broadcast_says_when_draws_its_fields_disabled_and_offers_cancel_send_where_save_would_stand(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->respond('GET', self::API, 200, self::broadcast(['status' => 'scheduled', 'sendAt' => '2030-01-20T18:00:00Z', 'sendOrderedBy' => A::personSummary('sender', 'Sample Sender')]));
        $this->api->respond('GET', self::API, 200, self::broadcast(['status' => 'sent', 'sendAt' => A::MOMENT, 'startedAt' => A::MOMENT, 'finishedAt' => A::MOMENT, 'recipientCounts' => null, 'results' => [self::results('email', 412, delivered: 400)]]));

        $page = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $sent = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $head = InPlace::part($page, 'broadcastHead');
        $this->assertMatchesRegularExpression('#Scheduled for <time[^>]*>20 Jan 2030, 18:00#', $head);
        $this->assertStringContainsString('Cancel this send?', $head);
        $this->assertStringContainsString('The broadcast goes back to a draft.', $head);
        $this->assertStringContainsString('action="http://localhost'.self::PAGE.'/send"', $head);
        $this->assertStringContainsString('data-mh-target="'.ShowBroadcast::SEND.'"', $head);
        $this->assertStringNotContainsString('data-testid="save"', $head);
        $this->assertStringNotContainsString('data-testid="more"', $head, 'Cancel send is its one act.');
        $this->assertStringContainsString('data-testid="broadcastFieldsOff">Its send is set. Cancel the send to change it.</div>', $page);
        $this->assertStringContainsString('<fieldset disabled class="mh-record__fields" data-testid="broadcastFields">', $page);
        $sentHead = InPlace::part($sent, 'broadcastHead');
        $this->assertMatchesRegularExpression('#Sent\. It finished <time#', $sentHead);
        $this->assertStringNotContainsString('data-testid="save"', $sentHead);
        $this->assertStringNotContainsString('cancelSend', $sentHead, 'A sent one has no act.');
        $this->assertStringNotContainsString('data-testid="more"', $sentHead);
        $this->assertMatchesRegularExpression('#href="\#broadcastResultsSection"[^>]*>Results<#', $sentHead);
    }

    public function test_a_sending_broadcast_shows_its_results_as_read_and_offers_to_stop(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->respond('GET', self::API, 200, self::sending(['channels' => ['email', 'text', 'chatChannel'], 'destinations' => [['pluginId' => A::id('chat'), 'destination' => 'C0PLACE01', 'name' => 'announcements', 'state' => 'sent']]]));

        $page = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $results = InPlace::part($page, 'broadcastResults');
        $head = InPlace::part($page, 'broadcastHead');
        $this->assertStringNotContainsString('data-mh-read-again', $results, 'The results do not read themselves again.');
        $this->assertStringContainsString('Sending now. Reload the page to see the latest results.', $head);
        $this->assertStringContainsString('data-testid="broadcastFieldsOff">It is being sent.</div>', $page);
        $this->assertMatchesRegularExpression('#Recipients.*Sent.*Delivered.*Bounced.*Complaints.*Unsubscribed.*Failed#s', $results);
        $this->assertMatchesRegularExpression('#Email</td>\s*<td[^>]*>412</td>\s*<td[^>]*>300</td>\s*<td[^>]*>290</td>\s*<td[^>]*>4</td>\s*<td[^>]*>1</td>\s*<td[^>]*>2</td>\s*<td[^>]*>3</td>#', $results);
        $this->assertMatchesRegularExpression('#Text</td>(\s*<td[^>]*>[^<]*</td>){5}\s*<td[^>]*>—</td>#', $results, 'Unsubscribed is for email alone.');
        $this->assertStringContainsString('Waiting: 139', $results);
        $this->assertMatchesRegularExpression('#data-testid="resultPlace">announcements <span[^>]*>Sent<#', $results, 'Each chat channel\'s post stands in Results.');
        $this->assertStringNotContainsString('data-testid="broadcastPlaces"', InPlace::part($page, 'broadcastDetails'), 'The chat channels are drawn once, in Results.');
        $this->assertStringContainsString('Stop this send?', $head);
        $this->assertStringContainsString('Those not yet sent to are not sent to.', $head);
    }

    public function test_the_new_broadcast_page_offers_the_lists_in_use_with_their_recipients_and_the_chat_rows(): void
    {
        $this->signInHolding([...self::ALL, 'system.plugin.view', 'system.pluginFault.view', 'system.pluginSetting.view']);
        $this->api->respond('GET', '/api/v1/mailingLists', 200, A::list([
            self::mailingList('members', 'Members', 412),
            self::mailingList('retired', 'Old list', 3, ['retiredAt' => A::MOMENT]),
            self::mailingList('imported', 'Imported announcements', 120, ['inCharge' => 'source']),
        ]));
        $this->api->respond('GET', '/api/v1/plugins', 200, A::list([['id' => A::id('chat'), 'etag' => '"re217dd9fb0209f45dab81694c9617a18"', 'name' => 'Sample chat', 'capability' => 'messageTransportInterface', 'sections' => [], 'filesMissing' => false]]));

        $page = $this->get('/admin/broadcasts/new');
        $html = (string) $page->getContent();

        self::assertAdminPage($page);
        $head = InPlace::part($html, 'broadcastNewHead');
        $this->assertStringContainsString('href="http://localhost/admin/broadcasts" title="Back to Broadcasts" data-testid="back"', $head);
        $this->assertMatchesRegularExpression('#form="broadcastNewForm"[^>]*data-testid="save">Create</button>#', $head);
        $this->assertStringNotContainsString('data-testid="discard"', $head);
        $this->assertMatchesRegularExpression('#<form id="broadcastNewForm"[^>]*action="http://localhost/admin/broadcasts" data-mh-page#', $html);
        $page->assertSeeInOrder(['New broadcast', 'It is kept as a draft.', 'Name', 'Send by', 'Email', 'Text', 'Chat channel', 'Subject', 'Body', 'Text version', 'Texts end with Reply STOP to end texts.', 'Mailing lists', 'Members', '412 recipients', 'Imported announcements', 'Managed by the import', 'Chat channels', 'Chat service', 'Sample chat', 'Channel']);
        $page->assertDontSee('Old list')->assertDontSee('mh-modal-page', false);
        $page->assertSee('name="channels[chatChannel]" value="1"', false)->assertSee('data-mh-shown-when="channels[chatChannel]:1"', false);
        $this->assertMatchesRegularExpression('#value="'.A::id('imported').'"[^>]*disabled#', $html);
        $this->assertMatchesRegularExpression('#name="idempotencyKey" value="[0-9a-f]{32}"#', $html);
        $this->assertSame(['capability' => 'messageTransportInterface', 'limit' => '200'], $this->api->callsTo('GET', '/api/v1/plugins')[0]['query']);
    }

    public function test_a_new_broadcast_is_sent_whole_with_its_key_and_goes_to_its_page(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->respond('POST', '/api/v1/broadcasts', 201, self::broadcast());
        $this->api->respond('POST', '/api/v1/broadcasts', 201, self::broadcast());
        $form = [
            'name' => 'Spring open house', 'idempotencyKey' => '0123456789abcdef0123456789abcdef',
            'channels' => ['email' => '1', 'chatChannel' => '1'],
            'longVersion' => ['subject' => 'Come see the shop', 'body' => 'Doors open at six.'], 'shortVersion' => ['body' => ''],
            'listsShown' => '1', 'lists' => [A::id('members')],
            'destinations' => [['pluginId' => A::id('chat'), 'destination' => 'announcements'], ['pluginId' => '', 'destination' => '']],
        ];

        $this->from(url('/admin/broadcasts/new'))->post('/admin/broadcasts', $form)->assertRedirect(url(self::PAGE))->assertSessionMissing(AdminFeedback::DONE);
        $this->from(url('/admin/broadcasts/new'))->post('/admin/broadcasts', $form)->assertRedirect(url(self::PAGE));

        $calls = $this->api->callsTo('POST', '/api/v1/broadcasts');
        $this->assertSame([
            'name' => 'Spring open house', 'channels' => ['email', 'chatChannel'],
            'longVersion' => ['subject' => 'Come see the shop', 'body' => 'Doors open at six.'],
            'lists' => [A::id('members')], 'destinations' => [['pluginId' => A::id('chat'), 'destination' => 'announcements']],
        ], $calls[0]['body']);
        $this->assertSame(['0123456789abcdef0123456789abcdef', '0123456789abcdef0123456789abcdef'], array_map(static fn (array $call): ?string => $call['headers']['Idempotency-Key'] ?? null, $calls), 'A second press sends the same key, so one broadcast is made.');
    }

    public function test_after_a_save_whose_outcome_is_not_known_the_new_broadcast_form_draws_the_key_that_was_sent(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->respond('GET', '/api/v1/mailingLists', 200, A::list([]));
        $this->api->respond('POST', '/api/v1/broadcasts', 503, A::refusal('unavailable', 'The member system is busy. Try again in a minute.'));

        $first = (string) $this->get('/admin/broadcasts/new')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', $first, $drawn));
        $key = $drawn[1] ?? '';
        $this->from('/admin/broadcasts/new')->post('/admin/broadcasts', ['name' => 'Spring open house', 'idempotencyKey' => $key]);
        $again = (string) $this->get('/admin/broadcasts/new')->assertOk()->getContent();

        $this->assertStringContainsString('name="idempotencyKey" value="'.$key.'"', $again, 'Pressing again repeats that sending.');
        $this->assertStringContainsString('value="Spring open house"', $again);
    }

    public function test_save_writes_the_draft_whole_with_its_tag_and_redraws_the_page_in_place_keeping_where_it_was_opened_from(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->respond('GET', self::API, 200, self::broadcast(['name' => 'Summer open house']));
        $this->api->fallback('GET', '/api/v1/mailingLists', 200, A::list([self::mailingList('members', 'Members', 412)]));
        $this->api->respond('PATCH', self::API, 200, self::broadcast(['name' => 'Summer open house']));
        $page = url(self::PAGE).'?'.self::kept();

        $this->call('PATCH', self::PAGE.'?'.self::kept(), ['etag' => self::TAG, 'drawn' => 'what the page drew',
            'name' => 'Summer open house', 'channels' => ['email' => '1'],
            'longVersion' => ['subject' => 'Come see the shop', 'body' => 'Doors open at six.'], 'shortVersion' => ['body' => ''],
            'listsShown' => '1', 'lists' => [A::id('members')],
        ], [], [], InPlace::pressed(ShowBroadcast::SAVE, $page))->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $done = session(AdminFeedback::DONE);
        $parts = InPlace::parts((string) $this->get(self::PAGE.'?'.self::kept(), InPlace::read(ShowBroadcast::SAVE))->assertOk()->getContent(), ShowBroadcast::SAVE);

        $call = $this->api->callsTo('PATCH', self::API)[0];
        $this->assertSame([
            'name' => 'Summer open house', 'channels' => ['email'],
            'longVersion' => ['subject' => 'Come see the shop', 'body' => 'Doors open at six.'], 'shortVersion' => null,
            'lists' => [A::id('members')], 'destinations' => [],
        ], $call['body']);
        $this->assertSame(self::TAG, $call['headers']['If-Match'] ?? null);
        $this->assertSame('Broadcast saved', $done);
        $this->assertStringContainsString('Summer open house', $parts['broadcastHead']);
        $this->assertStringContainsString('value="Summer open house"', $parts['broadcastDetails']);
        $this->assertSame([], $this->api->callsTo('POST', self::API.'/send'), 'Save sends nothing.');
        $this->assertSame([], $this->api->callsTo('POST', self::API.'/sendTest'));
    }

    public function test_a_form_sent_as_it_was_drawn_calls_nothing(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->fallback('GET', self::API, 200, self::broadcast(['channels' => ['email', 'chatChannel'], 'longVersion' => ['subject' => 'Come see the shop', 'body' => "Doors open at six.\nBring a friend."],
            'lists' => [['id' => A::id('members'), 'etag' => '"r470e8e2fa7f2d88e2b7dfebafcb2011d"', 'name' => 'Members'], ['id' => A::id('old'), 'etag' => '"r470e8e2fa7f2d88e2b7dfebafcb2011d"', 'name' => 'Old list']],
            'destinations' => [['pluginId' => A::id('chat'), 'destination' => 'announcements', 'name' => 'announcements', 'state' => 'waiting']]]));
        $this->api->fallback('GET', '/api/v1/mailingLists', 200, A::list([self::mailingList('makers', 'Makers', 40), self::mailingList('members', 'Members', 412)]));
        $this->api->respond('PATCH', self::API, 200, self::broadcast());
        $fields = self::fieldsOf((string) $this->get(self::PAGE.'?'.self::kept())->assertOk()->getContent());

        $this->patch(self::PAGE.'?'.self::kept(), $fields)->assertRedirect(url(self::PAGE).'?'.self::kept())->assertSessionHas(AdminFeedback::DONE, 'Nothing changed');
        $this->patch(self::PAGE, [...$fields, 'name' => 'Summer open house'])->assertRedirect(url(self::PAGE));

        $calls = $this->api->callsTo('PATCH', self::API);
        $this->assertCount(1, $calls, 'A form sent as drawn sends nothing; a changed one is sent once.');
        $this->assertSame(['name' => 'Summer open house', 'channels' => ['email', 'chatChannel'], 'longVersion' => ['subject' => 'Come see the shop', 'body' => "Doors open at six.\r\nBring a friend."],
            'shortVersion' => ['body' => 'Open house tonight at six.'], 'lists' => [A::id('members'), A::id('old')], 'destinations' => [['pluginId' => A::id('chat'), 'destination' => 'announcements']]], $calls[0]['body'],
            'What the old form sent, a list the answer does not hold kept by its name.');
    }

    public function test_a_page_opened_from_the_list_steps_through_it_under_its_status_and_every_press_keeps_the_list(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->fallback('GET', self::API, 200, self::broadcast(['channels' => ['email']]));
        $this->api->fallback('GET', '/api/v1/mailingLists', 200, A::list([]));
        $this->api->respond('GET', self::API.'/neighbors', 200, [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => A::id('newer'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Class news'],
            'next' => ['id' => A::id('older'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Winter news'],
            'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ]);
        $kept = ListUrl::FIELD.'='.rawurlencode('/admin/broadcasts?status=draft');

        $html = (string) $this->get(self::PAGE.'?'.$kept)->assertOk()->getContent();

        $head = InPlace::part($html, 'broadcastHead');
        $this->assertStringContainsString('href="/admin/broadcasts?status=draft" title="Back to the list" data-testid="back"', $head);
        $this->assertStringContainsString('href="'.url('/admin/broadcasts/'.A::id('newer')).'?'.$kept.'" rel="prev"', $head);
        $this->assertStringContainsString('href="'.url('/admin/broadcasts/'.A::id('older')).'?'.$kept.'" rel="next"', $head);
        $this->assertStringContainsString('2 of 3', $head);
        $this->assertSame(['status' => 'draft'], $this->api->callsTo('GET', self::API.'/neighbors')[0]['query'], 'The read is asked with the list\'s status.');
        foreach (['/previews', '/tests', '/send', ''] as $press) {
            $this->assertStringContainsString('http://localhost'.self::PAGE.$press.'?'.$kept.'"', $head.InPlace::part($html, 'broadcastDetails'), 'Each press keeps the list: '.$press);
        }
    }

    public function test_where_the_lists_cannot_be_read_the_field_is_disabled_and_a_change_leaves_them_as_they_are(): void
    {
        $this->signInHolding(['messages.broadcast.view', 'messages.broadcast.create', 'messages.broadcast.delete', 'messages.broadcast.edit', 'messages.broadcast.edit', 'messages.broadcast.edit', 'messages.messageTransport.view']);
        $this->api->respond('GET', self::API, 200, self::broadcast());
        $this->api->respond('PATCH', self::API, 200, self::broadcast());

        $form = $this->get(self::PAGE)->assertOk();
        $this->call('PATCH', self::PAGE, ['etag' => self::TAG, 'name' => 'Spring open house', 'channels' => ['email' => '1'], 'longVersion' => ['subject' => 'S', 'body' => 'B']]);

        $form->assertSee('You can\'t see mailing lists.', false);
        $this->assertMatchesRegularExpression('#<fieldset[^>]*data-testid="broadcastLists"[^>]*disabled#', (string) $form->getContent());
        $this->assertMatchesRegularExpression('#value="'.A::id('members').'" checked#', (string) $form->getContent(), 'The lists it goes to are shown, disabled.');
        $form->assertDontSee('name="listsShown"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/mailingLists'), 'The lists are not asked of a person whose role does not view them.');
        $body = $this->api->callsTo('PATCH', self::API)[0]['body'];
        $this->assertIsArray($body);
        $this->assertArrayNotHasKey('lists', $body);
    }

    public function test_with_script_off_add_channel_saves_nothing_and_draws_the_page_with_the_rows_typed_and_one_more(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->fallback('GET', '/api/v1/mailingLists', 200, A::list([]));
        $this->api->fallback('GET', self::API, 200, self::broadcast(['channels' => ['chatChannel']]));

        $this->post('/admin/broadcasts', ['name' => 'Spring open house', 'idempotencyKey' => '0123456789abcdef0123456789abcdef', 'channels' => ['chatChannel' => '1'],
            'destinations' => [['pluginId' => 'SomePlugin', 'destination' => 'general']], 'mhRepeater' => 'add destinations'])->assertRedirect(url('/admin/broadcasts/new'));
        $new = (string) $this->get('/admin/broadcasts/new')->assertOk()->getContent();
        $this->patch(self::PAGE.'?'.self::kept(), ['etag' => self::TAG, 'name' => 'Spring open house', 'channels' => ['chatChannel' => '1'],
            'destinations' => [['pluginId' => 'SomePlugin', 'destination' => 'general']], 'mhRepeater' => 'add destinations'])->assertRedirect(url(self::PAGE).'?'.self::kept());
        $draft = (string) $this->get(self::PAGE.'?'.self::kept())->assertOk()->getContent();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/broadcasts'), 'Add saves nothing.');
        $this->assertSame([], $this->api->callsTo('PATCH', self::API));
        foreach ([$new, $draft] as $page) {
            $this->assertStringContainsString('name="destinations[0][destination]" value="general"', $page);
            $this->assertStringContainsString('name="destinations[1][destination]" value=""', $page);
            $this->assertStringContainsString('value="Spring open house"', $page);
        }
        $this->assertStringContainsString('data-mh-record-changed', InPlace::part($draft, 'broadcastHead'));
    }

    public function test_a_refused_save_marks_the_chat_row_it_came_from_and_keeps_what_was_typed(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->respond('POST', '/api/v1/broadcasts', 422, A::refusal('unknownReference', 'A chat channel is at no chat service.', ['destinations.0.pluginId' => 'No chat service has this id.']));
        $this->api->respond('GET', '/api/v1/mailingLists', 200, A::list([]));

        $sent = $this->from('/admin/broadcasts/new')->post('/admin/broadcasts', [
            'name' => 'Spring open house', 'idempotencyKey' => '0123456789abcdef0123456789abcdef', 'channels' => ['chatChannel' => '1'],
            'shortVersion' => ['body' => 'Open house tonight.'], 'destinations' => [['pluginId' => '', 'destination' => ''], ['pluginId' => 'NoSuchPlugin', 'destination' => 'general']],
        ]);
        $form = $this->get('/admin/broadcasts/new');

        $sent->assertRedirect(url('/admin/broadcasts/new'));
        $form->assertSee('A chat channel is at no chat service.')->assertSee('Open house tonight.');
        $this->assertMatchesRegularExpression('#class="form-control is-invalid" id="broadcastPlacePlugin1" name="destinations\[1\]\[pluginId\]" value="NoSuchPlugin"#', (string) $form->getContent());
    }

    public function test_preview_of_the_saved_text_redraws_the_head_and_the_preview_section_after_the_form(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->respond('GET', self::API, 200, self::broadcast(['channels' => ['email', 'text']]));
        $this->api->fallback('GET', '/api/v1/mailingLists', 200, A::list([]));
        $this->api->respond('POST', self::API.'/preview', 200, ['messages' => [
            ['channel' => 'email', 'subject' => 'Come see the shop', 'body' => 'Hello Sample Person, doors open at six.', 'recipients' => 412],
            ['channel' => 'text', 'subject' => null, 'body' => 'Open house tonight at six. Reply STOP to end texts.', 'recipients' => 0],
        ]]);
        $page = url(self::PAGE).'?'.self::kept();

        $this->call('POST', self::PAGE.'/previews?'.self::kept(), [], [], [], InPlace::pressed(ShowBroadcast::PREVIEW, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page.'#broadcastPreviewSection');
        $parts = InPlace::parts((string) $this->get(self::PAGE.'?'.self::kept(), InPlace::read(ShowBroadcast::PREVIEW))->assertOk()->getContent(), ShowBroadcast::PREVIEW);

        $this->assertSame([], $this->api->callsTo('POST', self::API.'/preview')[0]['body'] ?? [], 'The saved versions are previewed.');
        $this->assertMatchesRegularExpression('#From the saved text|from the saved text#', $parts['broadcastPreview']);
        $this->assertMatchesRegularExpression('#Email.*Goes to 412 now.*Come see the shop.*Hello Sample Person, doors open at six\..*Text.*Goes to 0 now.*Reply STOP to end texts\.#s', $parts['broadcastPreview']);
        $this->assertStringContainsString('data-mh-reveal', $parts['broadcastPreview']);
        $this->assertMatchesRegularExpression('#href="\#broadcastPreviewSection"[^>]*>Preview<#', $parts['broadcastHead'], 'The head links to the preview once it is drawn.');
    }

    public function test_each_test_is_sent_to_the_person_alone_with_its_own_key_and_a_refusal_is_the_pages_notice_keeping_the_key(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->fallback('GET', self::API, 200, self::broadcast(['channels' => ['email', 'text']]));
        $this->api->fallback('GET', '/api/v1/mailingLists', 200, A::list([]));
        $this->api->respond('POST', self::API.'/sendTest', 202);
        $this->api->respond('POST', self::API.'/sendTest', 202);
        $this->api->respond('POST', self::API.'/sendTest', 503, A::refusal('unavailable', 'The member system is busy. Try again in a minute.'));
        $page = url(self::PAGE).'?'.self::kept();

        $drawn = (string) $this->get(self::PAGE.'?'.self::kept())->assertOk()->getContent();
        $this->assertSame(2, preg_match_all('/name="idempotencyKey" value="([0-9a-f]{32})"/', $drawn, $keys));
        $this->call('POST', self::PAGE.'/tests?'.self::kept(), ['version' => 'long', 'idempotencyKey' => $keys[1][0]], [], [], InPlace::pressed(ShowBroadcast::TEST, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $sent = (string) $this->get(self::PAGE.'?'.self::kept(), InPlace::read(ShowBroadcast::TEST))->assertOk()->getContent();
        // A second press of the same test, as a double click sends it: the same key, so the server sends once.
        $this->call('POST', self::PAGE.'/tests?'.self::kept(), ['version' => 'long', 'idempotencyKey' => $keys[1][0]], [], [], InPlace::pressed(ShowBroadcast::TEST, $page))->assertNoContent();
        $this->call('POST', self::PAGE.'/tests?'.self::kept(), ['version' => 'short', 'idempotencyKey' => $keys[1][1]], [], [], InPlace::pressed(ShowBroadcast::TEST, $page))->assertRedirect($page);
        $refused = (string) $this->get(self::PAGE.'?'.self::kept(), InPlace::read(ShowBroadcast::TEST))->assertOk()->getContent();

        $this->assertNotSame($keys[1][0], $keys[1][1], 'Each test carries a key of its own.');
        $calls = $this->api->callsTo('POST', self::API.'/sendTest');
        $this->assertSame([['version' => 'long'], ['version' => 'long'], ['version' => 'short']], array_column($calls, 'body'), 'No call names another person.');
        $this->assertSame([$keys[1][0], $keys[1][0], $keys[1][1]], array_map(static fn (array $call): ?string => $call['headers']['Idempotency-Key'] ?? null, $calls));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Test sent</div>', $sent);
        $this->assertMatchesRegularExpression('#data-mh-notice.*The member system is busy\. Try again in a minute\.#s', $refused, 'The refusal is the page\'s notice.');
        $this->assertStringContainsString('name="idempotencyKey" value="'.$keys[1][1].'"', $refused, 'After an outcome not known the press repeats that sending.');
    }

    public function test_the_send_window_says_from_the_servers_counts_how_many_each_channel_reaches(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->respond('GET', self::API, 200, self::broadcast(['channels' => ['email'], 'recipientCounts' => [['channel' => 'email', 'recipients' => 412]]]));
        $this->api->respond('GET', self::API, 200, self::broadcast(['channels' => ['email', 'text'], 'recipientCounts' => [['channel' => 'email', 'recipients' => 412], ['channel' => 'text', 'recipients' => 37]]]));
        $this->api->respond('GET', self::API, 200, self::broadcast(['channels' => ['email', 'text', 'chatChannel'], 'recipientCounts' => [['channel' => 'email', 'recipients' => 0], ['channel' => 'text', 'recipients' => 1], ['channel' => 'chatChannel', 'recipients' => 2]]]));
        $this->api->respond('GET', self::API, 200, self::broadcast(['channels' => ['email'], 'recipientCounts' => null]));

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
        $this->api->respond('POST', self::API.'/send', 202, self::sending());
        $this->api->respond('POST', self::API.'/send', 202, self::broadcast(['status' => 'scheduled', 'sendAt' => '2030-01-20T23:00:00Z']));
        $this->api->respond('GET', self::API, 200, self::sending());

        $this->call('PUT', self::PAGE.'/send', ['etag' => self::TAG, 'when' => 'now'], [], [], InPlace::fromModal($page))->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $now = (string) $this->get(self::PAGE, InPlace::read(ShowBroadcast::SEND))->assertOk()->getContent();
        $this->call('PUT', self::PAGE.'/send', ['etag' => self::TAG, 'when' => 'later', 'sendAt' => '2030-01-20T18:00', 'press' => 'later'], [], [], InPlace::fromModal($page))->assertNoContent();
        $later = (string) $this->get(self::PAGE, InPlace::read(ShowBroadcast::SEND))->assertOk()->getContent();

        $this->assertSame([['sendAt' => null], ['sendAt' => '2030-01-20T23:00:00Z']], array_column($this->api->callsTo('POST', self::API.'/send'), 'body'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Broadcast sent</div>', $now);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Broadcast scheduled</div>', $later);
        foreach (explode(' ', ShowBroadcast::SEND) as $part) {
            $this->assertNotSame('', InPlace::part($now, $part));
        }
    }

    public function test_the_send_goes_with_the_tag_its_window_was_drawn_with_and_a_change_since_is_drawn_in_place_from_the_broadcast_as_it_stands(): void
    {
        $this->signInHolding(self::ALL);
        $window = url(self::PAGE.'/send');
        $this->api->respond('GET', self::API, 200, self::broadcast());
        $this->api->respond('POST', self::API.'/send', 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->respond('GET', self::API, 200, self::broadcast(['etag' => '"r0000000000000000000000000000beef"', 'name' => 'Summer open house']));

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
        $this->api->respond('GET', self::API, 200, self::broadcast());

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
        $this->api->respond('GET', self::API, 200, self::broadcast());

        $again = $this->sendThroughReauthentication('POST', self::API.'/send', 202, self::sending(), url(self::PAGE.'/send').'?'.self::kept(), 'PUT', self::PAGE.'/send',
            ['when' => 'now', 'etag' => self::TAG, ListUrl::FIELD => '/admin/announcements/'.A::id('notice')], 'sendBroadcast', ['broadcastId' => self::BROADCAST]);

        $again->assertRedirect(url(self::PAGE).'?'.self::kept());
        $this->assertSame('Broadcast sent', session('admin.done'));
        $this->assertSame(['sendAt' => null], $this->api->callsTo('POST', self::API.'/send')[1]['body']);
    }

    public function test_schedule_is_sent_again_after_the_dialog_that_confirms_it_is_you_once_with_the_same_fields(): void
    {
        $this->signInHolding(self::ALL, 'America/New_York');
        $this->api->respond('GET', self::API, 200, self::broadcast());

        $again = $this->sendThroughReauthentication('POST', self::API.'/send', 202, self::broadcast(['status' => 'scheduled', 'sendAt' => '2030-01-20T23:00:00Z']), url(self::PAGE.'/send'), 'PUT', self::PAGE.'/send',
            ['when' => 'later', 'sendAt' => '2030-01-20T18:00', 'press' => 'later', 'etag' => self::TAG], 'sendBroadcast', ['broadcastId' => self::BROADCAST]);

        $again->assertRedirect(url(self::PAGE));
        $this->assertSame('Broadcast scheduled', session('admin.done'));
        $this->assertSame([['sendAt' => '2030-01-20T23:00:00Z'], ['sendAt' => '2030-01-20T23:00:00Z']], array_column($this->api->callsTo('POST', self::API.'/send'), 'body'), 'Refused once for the dialog, then sent once as it was typed.');
    }

    public function test_enter_in_the_date_field_takes_the_press_when_asks_for_and_a_mismatch_is_refused_before_any_call(): void
    {
        $this->signInHolding(self::ALL, 'America/New_York');
        $this->api->respond('GET', self::API, 200, self::broadcast());
        $this->api->respond('POST', self::API.'/send', 202, self::broadcast(['status' => 'scheduled', 'sendAt' => '2030-01-20T23:00:00Z']));

        $window = (string) $this->get(self::PAGE.'/send')->assertOk()->getContent();
        // Enter in a field presses the form's first submit button, which is Schedule.
        $this->assertMatchesRegularExpression('#data-testid="schedule" data-mh-shown-when="when:later" hidden>Schedule</button>\s*<button type="submit" class="btn btn-primary" data-mh-shown-when="when:now">Send now</button>#', $window);
        $this->from(self::PAGE.'/send')->put(self::PAGE.'/send', ['etag' => self::TAG, 'when' => 'now', 'sendAt' => '2030-01-20T18:00', 'press' => 'later'])->assertRedirect(url(self::PAGE.'/send'));
        $this->assertSame([], $this->api->callsTo('POST', self::API.'/send'), 'A mismatch is refused before any call.');
        $this->from(self::PAGE.'/send')->put(self::PAGE.'/send', ['etag' => self::TAG, 'when' => 'later', 'sendAt' => '2030-01-20T18:00', 'press' => 'later'])->assertRedirect(url(self::PAGE));

        $this->assertSame([['sendAt' => '2030-01-20T23:00:00Z']], array_column($this->api->callsTo('POST', self::API.'/send'), 'body'));
    }

    public function test_each_refusal_of_the_send_is_drawn_in_the_window_in_the_servers_words(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->respond('GET', self::API, 200, self::broadcast());
        $refusals = [
            [409, A::refusal('alreadySent', 'This broadcast has already been sent.')],
            [403, A::refusal('permissionMissing', 'You can\'t send to the list Members.', [], 'messages.broadcast.send')],
            [400, A::refusal('invalidArgument', 'The broadcast cannot be sent as it is.', ['sendAt' => 'This time has passed.', 'longVersion' => 'An email carries the long version: write it first.'])],
            [422, A::refusal('inChargeElsewhere', 'The list Imported is still kept in the system the import brings it from.')],
            [422, A::refusal('settingsNeeded', 'An email to a mailing list needs settings that are not set yet. Set them first.', ['organization.postalAddress' => 'The postal address is empty.'])],
            [422, A::refusal('channelUnsupported', 'No plugin sends texts.')],
        ];
        foreach ($refusals as [$status, $refusal]) {
            $this->api->respond('POST', self::API.'/send', $status, $refusal);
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
        $page = url(self::PAGE).'?'.self::kept();
        $this->api->respond('POST', self::API.'/cancelSend', 200, self::broadcast());
        $this->api->respond('POST', self::API.'/cancelSend', 200, self::sending(['status' => 'canceled', 'canceledAt' => A::MOMENT]));
        $this->api->respond('POST', self::API.'/cancelSend', 409, A::refusal('alreadySent', 'This send has finished.'));
        $this->api->respond('GET', self::API, 200, self::sending(['status' => 'canceled', 'canceledAt' => A::MOMENT]));

        $this->call('DELETE', self::PAGE.'/send?'.self::kept(), ['etag' => self::TAG], [], [], InPlace::pressed(ShowBroadcast::SEND, $page))->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $draft = session(AdminFeedback::DONE);
        $this->call('DELETE', self::PAGE.'/send?'.self::kept(), ['etag' => self::TAG], [], [], InPlace::pressed(ShowBroadcast::SEND, $page))->assertNoContent();
        $stopped = (string) $this->get(self::PAGE.'?'.self::kept(), InPlace::read(ShowBroadcast::SEND))->assertOk()->getContent();
        $this->call('DELETE', self::PAGE.'/send?'.self::kept(), ['etag' => self::TAG], [], [], InPlace::pressed(ShowBroadcast::SEND, $page))->assertRedirect($page);

        $this->assertNull($draft);
        $this->assertStringNotContainsString('data-testid="done"', $stopped);
        $this->assertStringContainsString('Canceled', InPlace::part($stopped, 'broadcastHead'));
        $this->assertSame([self::TAG, self::TAG, self::TAG], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $this->api->callsTo('POST', self::API.'/cancelSend')));
        $this->assertSame('This send has finished.', session('admin.refusal')['message'] ?? null);
    }

    public function test_delete_goes_back_to_the_list_it_was_opened_from_and_a_refusal_is_the_pages_notice(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->respond('DELETE', self::API, 204);
        $this->api->respond('DELETE', self::API, 204);
        $this->api->respond('DELETE', self::API, 409, A::refusal('alreadySent', 'A broadcast with a test on record is kept.'));
        $this->api->fallback('GET', self::API, 200, self::broadcast());
        $this->api->fallback('GET', '/api/v1/mailingLists', 200, A::list([]));
        $list = ListUrl::FIELD.'='.rawurlencode('/admin/broadcasts?status=draft');

        $this->delete(self::PAGE.'?'.$list, ['etag' => self::TAG])->assertRedirect('/admin/broadcasts?status=draft')->assertSessionMissing(AdminFeedback::DONE);
        $this->delete(self::PAGE.'?'.self::kept(), ['etag' => self::TAG])->assertRedirect(url('/admin/broadcasts'));
        $this->from(self::PAGE)->delete(self::PAGE.'?'.self::kept(), ['etag' => self::TAG])->assertRedirect(url(self::PAGE).'?'.self::kept());
        $html = (string) $this->get(self::PAGE.'?'.self::kept())->assertOk()->getContent();

        $this->assertSame([self::TAG, self::TAG, self::TAG], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $this->api->callsTo('DELETE', self::API)));
        $this->assertMatchesRegularExpression('#data-mh-notice.*A broadcast with a test on record is kept\.#s', $html);
    }

    public function test_delete_never_follows_a_place_it_was_opened_from_that_is_not_a_page_of_the_admin_screens(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->fallback('DELETE', self::API, 204);
        $untrusted = ['https://elsewhere.example/admin/broadcasts', '//elsewhere.example/admin/broadcasts', '/admin/broadcasts/../../elsewhere', '/broadcasts'];

        foreach ($untrusted as $from) {
            $location = $this->delete(self::PAGE.'?'.ListUrl::FIELD.'='.rawurlencode($from), ['etag' => self::TAG])->assertStatus(303)->headers->get('Location');
            $this->assertSame(url('/admin/broadcasts'), $location, $from);
        }
        $this->delete(self::PAGE.'?'.ListUrl::FIELD.'='.rawurlencode('/admin/broadcasts?status=sent'), ['etag' => self::TAG])->assertRedirect(url('/admin/broadcasts?status=sent'));
    }

    /**
     * The destination the page was opened from, an announcement's page, as an address's query carries it.
     */
    private static function kept(): string
    {
        return ListUrl::FIELD.'='.rawurlencode('/admin/announcements/'.A::id('notice'));
    }

    /**
     * What the page's form sends as it is drawn, as a browser sends it: each field that is not disabled, a box
     * only where it is ticked, and a text area's line breaks as two characters.
     *
     * @param  string  $html  The page.
     * @return array<string, mixed>
     */
    private static function fieldsOf(string $html): array
    {
        $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('form[data-testid="broadcastForm"]');
        self::assertNotNull($form, 'The page draws the form.');
        $pairs = [];
        foreach ($form->querySelectorAll('input, select, textarea') as $field) {
            $type = $field->getAttribute('type') ?? 'text';
            if (! $field->hasAttribute('name') || in_array($field->getAttribute('name'), ['_method', '_token'], true) || $field->hasAttribute('disabled') || $field->closest('fieldset[disabled]') !== null || $field->closest('template') !== null
                || $type === 'submit' || (in_array($type, ['checkbox', 'radio'], true) && ! $field->hasAttribute('checked'))) {
                continue;
            }
            $value = match ($field->tagName) {
                'TEXTAREA' => str_replace("\n", "\r\n", (string) $field->textContent),
                'SELECT' => (string) (($field->querySelector('option[selected]') ?? $field->querySelector('option'))?->getAttribute('value') ?? ''),
                default => (string) ($field->getAttribute('value') ?? ''),
            };
            $pairs[] = rawurlencode((string) $field->getAttribute('name')).'='.rawurlencode($value);
        }
        parse_str(implode('&', $pairs), $fields);

        /** @var array<string, mixed> $fields Each field by its name, nested as PHP reads a form. */
        return $fields;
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
            'lists' => [['id' => A::id('members'), 'etag' => '"r470e8e2fa7f2d88e2b7dfebafcb2011d"', 'name' => 'Members']], 'destinations' => [],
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
