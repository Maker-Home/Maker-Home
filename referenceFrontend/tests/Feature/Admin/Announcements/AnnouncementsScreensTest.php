<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Announcements;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Announcements\AnnouncementPlace;
use App\Http\Controllers\Admin\Announcements\AnnouncementWords;
use App\Http\Controllers\Admin\Announcements\ShowAnnouncement;
use App\Http\Middleware\AnswerModal;
use App\Support\Kit\NoPermission;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The announcement screens (docs/design.md MSG-12), with the client faked, so nothing is posted or sent
 * anywhere: the menu entry and who is offered it; the list with its columns and its status filter; the
 * form's Starts, Ends and Website, its ticks from the transports, their places and their persistent places,
 * a transport whose places cannot be read, and transports that cannot be read; the confirm, which says when
 * and names each tick and calls nothing, and a fault in Starts or Ends drawn on the form; the post, sent with
 * the form's one key, the same on a second press, again after the dialog that confirms it is you, and
 * refused in place; the announcement's page with where it went and each persistent place's state; Edit with
 * its moments, its version tag, an ended one and a stale save; Retire; and each control drawn disabled for a
 * person who may not post announcements, or because it has ended.
 */
final class AnnouncementsScreensTest extends AdminScreenTestCase
{
    private const string NOTICE = 'NoticeNoticeNoticeNot01';

    private const string API = '/api/v1/announcements/'.self::NOTICE;

    private const string PAGE = '/admin/announcements/'.self::NOTICE;

    /** The announcement's version tag, as its reads answer it. */
    private const string TAG = '"r5d1f0a3b6c2e4d7f8a9b0c1d2e3f4a5b"';

    /** The form's idempotency key, as a test sends it. */
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /** The end an announcement has, in UTC: a week after the moment the tests stop the clock on. */
    private const string ENDS_AT = '2030-01-22T09:30:00Z';

    /** That end as the form's field holds it, in UTC, the organization's zone of these tests. */
    private const string ENDS_TYPED = '2030-01-22T09:30';

    /** The moment the tests stop the clock on as Starts is filled with it. */
    private const string NOW_TYPED = '2030-01-15T09:30';

    private const array ALL = ['messages.broadcast.view', 'messages.broadcast.create', 'messages.broadcast.delete', 'messages.broadcast.edit', 'messages.broadcast.edit', 'messages.broadcast.edit', 'messages.messageTransport.view', 'messages.broadcast.send', 'messages.announcement.create', 'messages.announcement.delete', 'messages.announcement.edit', 'messages.broadcast.cancelSend'];

    public function test_the_menu_offers_announcements_after_broadcasts_to_a_person_who_may_read_broadcasts(): void
    {
        $this->signInHolding(['messages.broadcast.view', 'messages.directorySync.view']);
        $this->api->answer('GET', '/api/v1/announcements', 200, A::list([]));

        $offered = $this->get('/admin/announcements')->assertOk();

        self::assertMenuOffers($offered, 'Announcements');
        $offered->assertSeeInOrder(['<span class="nav-link-title">Broadcasts</span>', '<span class="nav-link-title">Announcements</span>', '<span class="nav-link-title">Directory sync</span>'], false);
        self::assertMenuEntryIn($offered, 'Announcements', 'Communications');
    }

    public function test_the_menu_offers_announcements_to_a_person_who_may_not_read_broadcasts_since_their_list_is_public(): void
    {
        $this->signInHolding(['messages.mailingList.view']);
        $this->api->answer('GET', '/api/v1/announcements', 200, A::list([]));

        self::assertMenuOffers($this->get('/admin/announcements')->assertOk(), 'Announcements');
    }

    public function test_the_status_filter_is_drawn_disabled_for_a_person_who_may_not_read_every_broadcast_and_sends_nothing(): void
    {
        $this->signInHolding(['messages.mailingList.view']);
        $this->api->answer('GET', '/api/v1/announcements', 200, A::list([]));

        $html = (string) $this->get('/admin/announcements')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<button[^>]*disabled[^>]*title="'.preg_quote(NoPermission::WORDS, '#').'"[^>]*data-testid="pill-status"#', $html, 'The filter is drawn disabled with the kit\'s words.');
        $this->assertSame(['limit' => '50', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/announcements')[0]['query']);
    }

    public function test_the_list_names_each_announcement_with_its_start_end_and_status_and_is_filtered_by_status(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', '/api/v1/announcements', 200, A::list([
            self::announcement(['id' => A::id('soon'), 'title' => 'Open house', 'status' => 'scheduled', 'startsAt' => '2030-01-20T18:00:00Z', 'endsAt' => '2030-01-27T18:00:00Z']),
            self::announcement(['id' => A::id('sent'), 'title' => 'Shop closed Saturday', 'websiteVisibility' => 'everyone', 'broadcastId' => A::id('broadcast')]),
            self::announcement(['id' => A::id('old'), 'title' => 'Old news', 'status' => 'ended', 'retiredAt' => A::MOMENT]),
        ], 'nextAnnouncements'));
        $this->api->answer('GET', '/api/v1/announcements', 200, A::list([]));

        $page = $this->get('/admin/announcements')->assertOk();
        $filtered = $this->get('/admin/announcements?status=ended')->assertOk();

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['<th scope="col">Title</th>', '<th scope="col">Starts</th>', '<th scope="col">Ends</th>', '<th scope="col">Status</th>'], false);
        $page->assertSeeInOrder(['Open house', '20 Jan 2030, 18:00', '27 Jan 2030, 18:00', 'Scheduled', 'Shop closed Saturday', '15 Jan 2030, 09:30', '22 Jan 2030, 09:30', 'Current', 'Old news', 'Ended']);
        $page->assertDontSee('Sample Poster')->assertDontSee('<th scope="col">Posted</th>', false)->assertDontSee('<th scope="col">Where</th>', false);
        $page->assertSee('href="http://localhost/admin/announcements/'.A::id('sent').'"', false);
        $page->assertSee('cursor=nextAnnouncements', false);
        $page->assertSee('data-testid="newAnnouncement">New announcement</a>', false);
        $page->assertSeeInOrder(['Scheduled', 'Current', 'Ended']);
        $filtered->assertSee('No announcements');
        $this->assertSame(['status' => 'ended', 'limit' => '50', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/announcements')[1]['query']);
    }

    public function test_new_announcement_is_drawn_disabled_for_a_person_who_may_not_post_them(): void
    {
        $this->signInHolding(['messages.broadcast.view']);
        $this->api->answer('GET', '/api/v1/announcements', 200, A::list([]));

        self::assertControlDisabled($this->get('/admin/announcements')->assertOk(), 'newAnnouncement');
    }

    public function test_the_form_asks_starts_filled_with_now_ends_and_the_website_and_offers_each_channel_place_and_persistent_place(): void
    {
        $this->signInHolding(self::ALL);
        $this->travelTo(new \DateTimeImmutable('2030-01-15T09:30:42Z'));
        $this->api->answer('GET', '/api/v1/messageTransports', 200, A::list([
            self::transport('mail', 'Sample mail', ['email', 'text']),
            self::transport('chat', 'Sample chat', ['chatChannel']),
            self::transport('plain', 'Sample chat three', ['chatChannel']),
            self::transport('down', 'Sample chat two', ['chatChannel']),
        ]));
        $this->api->answer('GET', '/api/v1/messageTransports/'.A::id('chat').'/sharedPlaces', 200, A::list([self::place('C0001', '#general', 250), self::place('C0002', '#shop-news')]));
        $this->api->answer('GET', '/api/v1/messageTransports/'.A::id('plain').'/sharedPlaces', 200, A::list([self::place('C0003', '#random')]));
        $this->api->answer('GET', '/api/v1/messageTransports/'.A::id('down').'/sharedPlaces', 503, A::refusal('unavailable', 'The chat service did not answer. Try again in a minute.'));

        $page = $this->get('/admin/announcements/new')->assertOk();
        $html = (string) $page->getContent();

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['New announcement', 'Title', 'Body', '*text*', 'Starts', 'Ends', 'Website', 'Everyone', 'Signed in only', 'Send to',
            'Sample mail', 'Email: members in good standing', 'Text: members who agreed to texts',
            'Sample chat', '#general', '#shop-news', 'Persistent places', '#general description (added after what it holds, 250 characters in all)',
            'Sample chat three', '#random', 'Sample chat two', 'The chat service did not answer. Try again in a minute.'], false);
        $page->assertDontSee('Homepage')->assertDontSee('tickWebsite', false)->assertDontSee('file:id', false);
        $this->assertSame(1, substr_count($html, 'Persistent places'), 'A transport that lists no persistent place draws no such heading.');
        $this->assertMatchesRegularExpression('#type="datetime-local" class="form-control" id="announcement-startsAt" name="startsAt"\s+value="'.self::NOW_TYPED.'"#', $html);
        $this->assertStringContainsString('<input type="hidden" name="startsAtShown" value="'.self::NOW_TYPED.'">', $html);
        $this->assertMatchesRegularExpression('#id="announcement-endsAt" name="endsAt"\s+value=""[^>]*required#', $html);
        $this->assertMatchesRegularExpression('#name="websiteVisibility" value="signedIn" checked#', $html);
        $this->assertDoesNotMatchRegularExpression('#name="websiteVisibility" value="everyone" checked#', $html);
        $this->assertStringContainsString('name="channels[email]" value="1"', $html);
        $this->assertStringContainsString('name="places[]" value="'.e((new AnnouncementPlace(A::id('chat'), 'C0002', '#shop-news', 'Sample chat'))->value()).'"', $html);
        $this->assertStringContainsString('name="persistentPlaces[]" value="'.e((new AnnouncementPlace(A::id('chat'), 'C0001', '#general', 'Sample chat'))->value()).'"', $html);
        $this->assertSame(1, substr_count($html, 'name="persistentPlaces[]"'));
        $this->assertSame(1, preg_match_all('/name="idempotencyKey" value="[0-9a-f]{32}"/', $html), 'The form carries one key.');
        $this->assertStringContainsString('action="http://localhost/admin/announcements/review"', $html);
    }

    public function test_where_the_transports_cannot_be_read_the_form_says_so_and_still_asks_the_rest(): void
    {
        $this->signInHolding(['messages.broadcast.view', 'messages.broadcast.send', 'messages.announcement.create', 'messages.announcement.delete', 'messages.announcement.edit', 'messages.broadcast.cancelSend']);
        $this->api->answer('GET', '/api/v1/messageTransports', 403, A::refusal('permissionMissing', 'You can\'t see the message transports.', permission: 'messages.messageTransport.view'));

        $page = $this->get('/admin/announcements/new')->assertOk();

        $page->assertSeeInOrder(['Starts', 'Ends', 'Website', 'You can&#039;t see the message transports.'], false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/messageTransports/'.A::id('chat').'/sharedPlaces'));
    }

    public function test_the_confirm_says_when_and_who_sees_it_and_names_each_tick_carries_the_form_and_its_key_and_calls_nothing_of_announcements(): void
    {
        $this->signInHolding(self::ALL);
        $calls = count($this->api->calls);

        $page = $this->post('/admin/announcements/review', self::typed())->assertOk();
        $later = $this->post('/admin/announcements/review', [...self::typed(), 'startsAt' => '2030-01-16T18:00', 'websiteVisibility' => 'signedIn'])->assertOk();

        $page->assertSeeInOrder(['Post this announcement?', 'Shop closed Saturday',
            'It is shown from now until 22 Jan 2030, 09:30 UTC.', 'It is shown on the website to everyone, visitors included.',
            'It is sent by email to every member in good standing.', 'It is sent by text to every member who agreed to texts.',
            'It is posted to #general on Sample chat.', 'It is kept in #general description on Sample chat until it ends.', 'What is sent can&#039;t be taken back.'], false);
        $page->assertDontSee('homepage');
        $later->assertSeeInOrder(['It is shown from 16 Jan 2030, 18:00 UTC until 22 Jan 2030, 09:30 UTC.', 'It is shown on the website to everyone signed in.']);
        $page->assertSee('<input type="hidden" name="idempotencyKey" value="'.self::KEY.'">', false);
        $page->assertSee('action="http://localhost/admin/announcements"', false);
        $page->assertSee('<input type="hidden" name="channels[text]" value="1">', false);
        $page->assertSee('<input type="hidden" name="endsAt" value="'.self::ENDS_TYPED.'">', false);
        $page->assertSee('<input type="hidden" name="websiteVisibility" value="everyone">', false);
        $page->assertSee('name="persistentPlaces[]"', false);
        $this->assertSame([], array_filter(array_slice($this->api->calls, $calls), static fn (array $call): bool => str_contains($call['path'], 'announcements') || str_contains($call['path'], 'messageTransports')), 'The confirm asks nothing of the API.');
    }

    public function test_an_empty_ends_or_a_moment_that_cannot_be_read_is_drawn_on_the_form_with_what_was_typed_and_no_confirm(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->fallback('GET', '/api/v1/messageTransports', 200, A::list([]));
        $form = url('/admin/announcements/new');

        $this->post('/admin/announcements/review', [...self::typed(), 'endsAt' => ''], InPlace::fromModal(url('/admin/announcements')))->assertRedirect($form);
        $noEnd = (string) $this->get($form)->assertOk()->getContent();
        $this->post('/admin/announcements/review', [...self::typed(), 'startsAt' => 'Saturday'], InPlace::fromModal(url('/admin/announcements')))->assertRedirect($form);
        $unread = (string) $this->get($form)->assertOk()->getContent();
        $this->post('/admin/announcements', [...self::typed(), 'endsAt' => ''])->assertRedirect($form);

        $this->assertMatchesRegularExpression('#class="form-control is-invalid" id="announcement-endsAt".*Give the date and time it ends\.#s', $noEnd);
        $this->assertStringContainsString('value="Shop closed Saturday"', $noEnd);
        $this->assertStringContainsString('name="idempotencyKey" value="'.self::KEY.'"', $noEnd, 'The form keeps its key.');
        $this->assertStringNotContainsString('Post this announcement?', $noEnd);
        $this->assertMatchesRegularExpression('#class="form-control is-invalid" id="announcement-startsAt" name="startsAt"\s+value="Saturday"#', $unread);
        $this->assertStringContainsString('Give a date and a time, or leave it empty.', $unread);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/announcements'), 'Nothing is posted.');
    }

    public function test_a_post_sends_every_tick_once_with_the_forms_key_leaves_an_unchanged_start_out_and_a_second_press_repeats_it(): void
    {
        $this->signInHolding(self::ALL);
        $this->travelTo(new \DateTimeImmutable(A::MOMENT));
        $list = url('/admin/announcements');
        $this->api->answer('POST', '/api/v1/announcements', 201, self::announcement(['websiteVisibility' => 'everyone', 'broadcastId' => A::id('broadcast')]));
        $this->api->answer('POST', '/api/v1/announcements', 201, self::announcement(['websiteVisibility' => 'everyone', 'broadcastId' => A::id('broadcast')]));

        $this->call('POST', '/admin/announcements', self::typed(), [], [], InPlace::fromModal($list))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url(self::PAGE));
        $this->travelTo(new \DateTimeImmutable('2030-01-15T21:10:07Z'));
        $this->call('POST', '/admin/announcements', self::typed(), [], [], InPlace::fromModal($list))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url(self::PAGE));

        $calls = $this->api->callsTo('POST', '/api/v1/announcements');
        $this->assertSame([
            'title' => 'Shop closed Saturday', 'body' => "The shop is closed for a *clean-up*.\n- Bring gloves",
            'endsAt' => self::ENDS_AT, 'websiteVisibility' => 'everyone', 'channels' => ['email', 'text'],
            'sharedPlaces' => [['pluginId' => A::id('chat'), 'place' => 'C0001']],
            'persistentPlaces' => [['pluginId' => A::id('chat'), 'place' => 'C0001']],
        ], $calls[0]['body']);
        $this->assertSame(self::KEY, $calls[0]['headers']['Idempotency-Key'] ?? null);
        $this->assertSame(self::KEY, $calls[1]['headers']['Idempotency-Key'] ?? null, 'A second press sends the same key, so the server sends nothing again.');
        $this->assertSame($calls[0]['body'], $calls[1]['body']);
        $this->assertSame('Posted.', session('admin.done'));
    }

    public function test_a_post_with_a_changed_start_and_no_tick_sends_the_start_and_no_channel_or_place(): void
    {
        $this->signInHolding(self::ALL, 'America/New_York');
        $this->api->answer('POST', '/api/v1/announcements', 201, self::announcement());

        $this->post('/admin/announcements', ['title' => 'Open late', 'body' => 'Open until ten.', 'idempotencyKey' => self::KEY,
            'startsAt' => '2030-01-16T18:00', 'startsAtShown' => self::NOW_TYPED, 'endsAt' => self::ENDS_TYPED])->assertRedirect(url(self::PAGE));

        $this->assertSame(['title' => 'Open late', 'body' => 'Open until ten.', 'endsAt' => '2030-01-22T14:30:00Z', 'websiteVisibility' => 'signedIn', 'startsAt' => '2030-01-16T23:00:00Z'],
            $this->api->callsTo('POST', '/api/v1/announcements')[0]['body'], 'Each moment is read in the organization\'s time.');
    }

    public function test_back_from_the_confirm_posts_nothing_and_draws_the_form_with_what_was_typed_and_the_same_key(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', '/api/v1/messageTransports', 200, A::list([self::transport('mail', 'Sample mail', ['email', 'text']), self::transport('chat', 'Sample chat', ['chatChannel'])]));
        $this->api->answer('GET', '/api/v1/messageTransports/'.A::id('chat').'/sharedPlaces', 200, A::list([self::place('C0001', '#general', 250), self::place('C0002', '#shop-news')]));

        $form = (string) $this->post('/admin/announcements', [...self::typed(), 'startsAt' => '2030-01-16T18:00', 'press' => 'back'])->assertOk()->getContent();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/announcements'));
        $this->assertStringContainsString('name="idempotencyKey" value="'.self::KEY.'"', $form);
        $this->assertStringContainsString('value="Shop closed Saturday"', $form);
        $this->assertMatchesRegularExpression('#name="startsAt"\s+value="2030-01-16T18:00"#', $form);
        $this->assertStringContainsString('<input type="hidden" name="startsAtShown" value="'.self::NOW_TYPED.'">', $form);
        $this->assertMatchesRegularExpression('#name="endsAt"\s+value="'.self::ENDS_TYPED.'"#', $form);
        $this->assertStringContainsString('name="websiteVisibility" value="everyone" checked', $form);
        $this->assertStringContainsString('name="channels[text]" value="1" checked', $form);
        $this->assertMatchesRegularExpression('#C0001[^>]*" checked data-testid="tickPlace"#', $form);
        $this->assertMatchesRegularExpression('#C0001[^>]*" checked data-testid="tickPersistent"#', $form);
        $this->assertDoesNotMatchRegularExpression('#C0002[^>]*" checked#', $form);
    }

    public function test_the_post_is_sent_again_after_the_dialog_that_confirms_it_is_you_once_with_the_same_key(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', '/api/v1/announcements', 200, A::list([]));

        $again = $this->sendThroughReauthentication('POST', '/api/v1/announcements', 201, self::announcement(), url('/admin/announcements'), 'POST', '/admin/announcements',
            ['title' => 'Open late', 'body' => 'Open until ten.', 'idempotencyKey' => self::KEY, 'endsAt' => self::ENDS_TYPED, 'channels' => ['email' => '1']], 'postAnnouncement', []);

        $again->assertRedirect(url(self::PAGE));
        $calls = $this->api->callsTo('POST', '/api/v1/announcements');
        $this->assertSame([self::KEY, self::KEY], array_map(static fn (array $call): ?string => $call['headers']['Idempotency-Key'] ?? null, $calls));
        $this->assertSame($calls[0]['body'], $calls[1]['body']);
    }

    public function test_each_refusal_of_the_post_goes_back_to_the_form_in_the_servers_words_with_what_was_typed_and_ticked(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->fallback('GET', '/api/v1/messageTransports', 200, A::list([self::transport('mail', 'Sample mail', ['email', 'text']), self::transport('chat', 'Sample chat', ['chatChannel'])]));
        $this->api->fallback('GET', '/api/v1/messageTransports/'.A::id('chat').'/sharedPlaces', 200, A::list([self::place('C0001', '#general', 250)]));
        $refusals = [
            [422, A::refusal('unknownReference', 'Sample chat does not list that place now.', ['persistentPlaces.0.place' => 'Choose a place the chat service lists.'])],
            [422, A::refusal('settingsNeeded', 'An email to every member needs settings that are not set yet. Set them first.')],
            [400, A::refusal('malformed', 'The announcement cannot be posted as it is.', ['endsAt' => 'The end must come after the start.'])],
        ];
        foreach ($refusals as [$status, $refusal]) {
            $this->api->answer('POST', '/api/v1/announcements', $status, $refusal);
        }

        $drawn = [];
        foreach ($refusals as $ignored) {
            $this->from(url('/admin/announcements'))->post('/admin/announcements', self::typed(), InPlace::fromModal(url('/admin/announcements')))->assertRedirect(url('/admin/announcements/new'));
            $drawn[] = (string) $this->get('/admin/announcements/new')->assertOk()->getContent();
        }

        foreach ($refusals as $index => [$status, $refusal]) {
            $this->assertMatchesRegularExpression('#data-mh-modal-refusal.*'.preg_quote(htmlspecialchars($refusal['error']['message'], ENT_QUOTES), '#').'#s', $drawn[$index]);
            $this->assertStringContainsString('value="Shop closed Saturday"', $drawn[$index]);
            $this->assertStringContainsString('name="websiteVisibility" value="everyone" checked', $drawn[$index]);
            $this->assertMatchesRegularExpression('#C0001[^>]*" checked data-testid="tickPlace"#', $drawn[$index]);
            $this->assertMatchesRegularExpression('#C0001[^>]*" checked data-testid="tickPersistent"#', $drawn[$index]);
        }
        $this->assertStringContainsString('The end must come after the start.', $drawn[2]);
        $this->assertMatchesRegularExpression('#class="form-control is-invalid" id="announcement-endsAt"#', $drawn[2]);
        $this->assertCount(3, $this->api->callsTo('POST', '/api/v1/announcements'), 'Each press is sent once, and nothing more.');
    }

    public function test_the_page_shows_the_text_drawn_with_its_marks_and_where_it_went_with_its_period_each_place_and_state_read_again_while_sending(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', self::API, 200, self::announcement(['websiteVisibility' => 'everyone', 'broadcastId' => A::id('broadcast'),
            'body' => "# Clean-up\nThe shop is closed for a *clean-up*.\n<script>alert(1)</script> [Details](https://example.org/news) [Bad](javascript:alert(1))",
            'persistentPlaces' => [self::persistent('C0001', '#general', 'shown')]]));
        $this->api->answer('GET', '/api/v1/broadcasts/'.A::id('broadcast'), 200, self::broadcast());

        $page = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $text = InPlace::part($page, 'announcementText');
        $this->assertStringContainsString('<h3 class="mt-3">Clean-up</h3>', $text);
        $this->assertStringContainsString('<em>clean-up</em>', $text);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $text);
        $this->assertStringContainsString('<a href="https://example.org/news" rel="noopener noreferrer">Details</a>', $text);
        $this->assertStringNotContainsString('href="javascript', $text);
        $where = InPlace::part($page, 'announcementWhere');
        $this->assertStringContainsString('data-mh-read-again="'.ShowAnnouncement::READ_AGAIN_SECONDS.'"', $where);
        $this->assertMatchesRegularExpression('#Starts.*15 Jan 2030, 09:30.*Ends.*22 Jan 2030, 09:30.*Website.*Everyone.*Email.*300 of 412 sent, 3 failed.*\#general.*Sent.*C0002.*Waiting.*\#general description.*badge bg-success-lt[^>]*>Shown<.*Sending#s', $where);
        $this->assertStringNotContainsString('Homepage', $where);
        $this->assertStringNotContainsString('C0001', $where, 'A place with a name shows its name, not its id.');
        $this->assertStringContainsString('href="http://localhost/admin/broadcasts/'.A::id('broadcast').'"', $where);
        $this->assertStringContainsString('Delete Shop closed Saturday?', InPlace::part($page, 'announcementActions'));
        $this->assertStringContainsString('What was sent stays sent.', InPlace::part($page, 'announcementActions'));
    }

    public function test_each_persistent_places_state_is_said_in_words_and_the_page_is_read_again_while_one_waits_for_the_next_run(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', self::API, 200, self::announcement(['persistentPlaces' => [
            self::persistent('P1', '#a', 'waiting', 'start'),
            self::persistent('P2', '#b', 'waiting', 'room'),
            self::persistent('P3', '#c', 'waiting', 'plugin'),
            self::persistent('P4', '#d', 'waiting', 'nextRun'),
            self::persistent('P5', '#e', 'takenDown'),
            self::persistent('P6', '#f', 'failed', null, 'The channel is archived.'),
            self::persistent('P7', '#g', 'shown', null, null, true),
        ]]));
        $this->api->answer('GET', self::API, 200, self::announcement(['persistentPlaces' => [self::persistent('P4', '#d', 'waiting', 'nextRun', null, true)]]));

        $where = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'announcementWhere');
        $changed = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'announcementWhere');

        $this->assertMatchesRegularExpression('#\#a description.*>Waiting for the start<.*\#b description.*>No room in the place<.*\#c description.*>Waiting: the plugin is off<.*\#d description.*>Waiting<.*\#e description.*>Taken down<.*'
            .'\#f description.*badge bg-danger-lt[^>]*>Failed: The channel is archived\.<.*\#g description.*badge bg-warning-lt[^>]*>Changed by someone; left as it is<#s', $where);
        $this->assertStringContainsString('data-mh-read-again="'.ShowAnnouncement::READ_AGAIN_SECONDS.'"', $where);
        $this->assertStringContainsString('>'.AnnouncementWords::CHANGED.'<', $changed);
        $this->assertStringNotContainsString('>Waiting<', $changed, 'A place someone changed says so, not that it waits.');
        $this->assertStringNotContainsString('data-mh-read-again', $changed);
    }

    public function test_where_nothing_was_sent_the_page_reads_no_broadcast_and_is_not_read_again(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', self::API, 200, self::announcement());

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSee('Signed in only')->assertDontSee('data-mh-read-again', false)->assertDontSee('Open the broadcast');
        $this->assertSame([], array_filter($this->api->calls, static fn (array $call): bool => str_starts_with($call['path'], '/api/v1/broadcasts')));
    }

    public function test_edit_and_retire_are_drawn_disabled_for_a_person_who_may_not_post_and_for_an_ended_one_with_when_it_ended(): void
    {
        $this->signInHolding(['messages.broadcast.view']);
        $this->api->answer('GET', self::API, 200, self::announcement());
        $this->api->answer('GET', self::API, 200, self::announcement(['status' => 'ended', 'retiredAt' => '2030-01-18T12:00:00Z']));
        $this->api->answer('GET', self::API, 200, self::announcement(['status' => 'ended']));

        $actions = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'announcementActions');
        $retired = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'announcementActions');
        $ended = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'announcementActions');

        InPlace::assertDisabledIn($actions, 'editAnnouncement');
        InPlace::assertDisabledIn($actions, 'retireAnnouncement');
        foreach ([$retired, $ended] as $over) {
            InPlace::assertDisabledIn($over, 'editAnnouncement', 'It has ended.');
            InPlace::assertDisabledIn($over, 'retireAnnouncement', 'It has ended.');
        }
        $this->assertMatchesRegularExpression('#Retired <time datetime="2030-01-18T12:00:00Z">18 Jan 2030, 12:00 UTC</time>\s*\.#', $retired);
        $this->assertMatchesRegularExpression('#Ended <time datetime="2030-01-22T09:30:00Z">22 Jan 2030, 09:30 UTC</time>\s*\.#', $ended);
        $this->assertControlsDisabledNotLeftOut(self::PAGE, [PermissionKey::MessagesBroadcastView], function (): void {
            $this->api->answer('GET', self::API, 200, self::announcement());
        });
    }

    public function test_edit_of_a_scheduled_one_sends_a_changed_start_the_end_and_the_website_with_the_version_tag_and_redraws_the_page_in_place(): void
    {
        $this->signInHolding(self::ALL);
        $scheduled = self::announcement(['status' => 'scheduled', 'startsAt' => '2030-01-16T18:00:00Z']);
        $this->api->answer('GET', self::API, 200, $scheduled);
        $this->api->answer('PATCH', self::API, 200, self::announcement(['title' => 'Shop closed Sunday']));
        $this->api->answer('GET', self::API, 200, self::announcement(['title' => 'Shop closed Sunday']));

        $form = (string) $this->get(self::PAGE.'/edit')->assertOk()->getContent();
        $this->call('PATCH', self::PAGE, ['etag' => self::TAG, 'title' => 'Shop closed Sunday', 'body' => 'Closed all day.', 'websiteVisibility' => 'everyone',
            'startsAt' => '2030-01-17T18:00', 'startsAtShown' => '2030-01-16T18:00:00+00:00', 'endsAt' => '2030-01-24T09:30', 'endsAtShown' => self::ENDS_AT], [], [], InPlace::fromModal(url(self::PAGE)))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url(self::PAGE));
        $done = session('admin.done');
        $parts = InPlace::parts((string) $this->get(self::PAGE, InPlace::read(ShowAnnouncement::CHANGE))->assertOk()->getContent(), ShowAnnouncement::CHANGE);

        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', $form);
        $this->assertStringContainsString('value="Shop closed Saturday"', $form);
        $this->assertMatchesRegularExpression('#id="announcementChange-startsAt" name="startsAt"\s+value="2030-01-16T18:00"\s+data-testid="announcementStarts"\s*>#', $form);
        $this->assertMatchesRegularExpression('#name="endsAt"\s+value="'.self::ENDS_TYPED.'"#', $form);
        $this->assertStringContainsString('<input type="hidden" name="startsAtShown" value="2030-01-16T18:00:00+00:00">', $form);
        $this->assertStringContainsString('name="websiteVisibility" value="signedIn" checked', $form);
        $this->assertStringNotContainsString('type="checkbox"', $form, 'No tick is offered.');
        $call = $this->api->callsTo('PATCH', self::API)[0];
        $this->assertSame(['title' => 'Shop closed Sunday', 'body' => 'Closed all day.', 'websiteVisibility' => 'everyone', 'startsAt' => '2030-01-17T18:00:00Z', 'endsAt' => '2030-01-24T09:30:00Z'], $call['body']);
        $this->assertSame(self::TAG, $call['headers']['If-Match'] ?? null);
        $this->assertStringContainsString('Shop closed Sunday', $parts['announcementHead']);
        $this->assertSame('Saved.', $done);
    }

    public function test_edit_of_a_current_one_draws_starts_disabled_and_sends_no_start(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', self::API, 200, self::announcement());
        $this->api->answer('PATCH', self::API, 200, self::announcement());

        $form = (string) $this->get(self::PAGE.'/edit')->assertOk()->getContent();
        $this->call('PATCH', self::PAGE, ['etag' => self::TAG, 'title' => 'Shop closed Saturday', 'body' => 'Closed.', 'websiteVisibility' => 'signedIn',
            'startsAtShown' => A::MOMENT, 'endsAt' => self::ENDS_TYPED, 'endsAtShown' => self::ENDS_AT], [], [], InPlace::fromModal(url(self::PAGE)))->assertNoContent();

        $this->assertMatchesRegularExpression('#name="startsAt"\s+value="'.self::NOW_TYPED.'"[^>]*disabled[^>]*>\s*<div class="form-hint" id="announcementChange-startsAt-hint">It has started\.</div>#', $form);
        $this->assertSame(['title' => 'Shop closed Saturday', 'body' => 'Closed.', 'websiteVisibility' => 'signedIn', 'endsAt' => self::ENDS_AT], $this->api->callsTo('PATCH', self::API)[0]['body'],
            'An end sent back as it showed keeps its moment, and no start is sent.');
    }

    public function test_the_save_is_sent_again_after_the_dialog_that_confirms_it_is_you(): void
    {
        $this->signInHolding(self::ALL);

        $again = $this->sendThroughReauthentication('PATCH', self::API, 200, self::announcement(), url(self::PAGE.'/edit'), 'PATCH', '/admin/announcements/'.self::NOTICE,
            ['etag' => self::TAG, 'title' => 'Open late', 'body' => 'Open until ten.', 'websiteVisibility' => 'signedIn', 'endsAt' => self::ENDS_TYPED, 'endsAtShown' => self::ENDS_AT], 'changeAnnouncement', ['announcementId' => self::NOTICE]);

        $again->assertRedirect(url(self::PAGE));
        $calls = $this->api->callsTo('PATCH', self::API);
        $this->assertCount(2, $calls);
        $this->assertSame($calls[0]['body'], $calls[1]['body']);
    }

    public function test_a_refusal_of_the_save_an_ended_one_and_one_made_since_by_someone_else_among_them_is_drawn_in_the_form_with_what_was_typed(): void
    {
        $this->signInHolding(self::ALL);
        $form = url(self::PAGE.'/edit');
        $this->api->answer('PATCH', self::API, 409, A::refusal('announcementEnded', 'This announcement has ended. Post a new one instead.'));
        $this->api->answer('GET', self::API, 200, self::announcement(['status' => 'ended']));
        $this->api->answer('PATCH', self::API, 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->answer('GET', self::API, 200, self::announcement(['etag' => '"r0000000000000000000000000000beef"', 'title' => 'Shop closed all weekend']));
        $typed = ['etag' => self::TAG, 'title' => 'Shop closed Sunday', 'body' => 'Closed all day.', 'websiteVisibility' => 'everyone', 'endsAt' => '2030-01-24T09:30', 'endsAtShown' => self::ENDS_AT];

        $this->call('PATCH', self::PAGE, $typed, [], [], InPlace::fromModal(url(self::PAGE)))->assertRedirect($form);
        $ended = $this->get($form)->assertOk();
        $this->call('PATCH', self::PAGE, $typed, [], [], InPlace::fromModal(url(self::PAGE)))->assertRedirect($form);
        $again = $this->get($form)->assertOk();

        $ended->assertSeeInOrder(['data-testid="refusal"', 'This announcement has ended. Post a new one instead.'], false);
        $ended->assertSee('value="2030-01-24T09:30"', false)->assertSee('name="websiteVisibility" value="everyone" checked', false);
        $again->assertSeeInOrder(['Edit Shop closed all weekend', 'data-testid="refusal"', 'Someone changed this since you opened it. Open it again and make your change there.'], false);
        $again->assertSee('value="Shop closed Sunday"', false)->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
        $this->assertCount(2, $this->api->callsTo('PATCH', self::API));
    }

    public function test_retire_sends_the_version_tag_and_redraws_the_page_in_place_and_a_refusal_stands_beside_it(): void
    {
        $this->signInHolding(self::ALL);
        $page = url(self::PAGE);
        $this->api->answer('DELETE', self::API, 200, self::announcement(['status' => 'ended', 'retiredAt' => A::MOMENT]));
        $this->api->answer('GET', self::API, 200, self::announcement(['status' => 'ended', 'retiredAt' => A::MOMENT]));
        $this->api->answer('DELETE', self::API, 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->answer('GET', self::API, 200, self::announcement());

        $this->call('DELETE', self::PAGE, ['etag' => self::TAG], [], [], InPlace::pressed(ShowAnnouncement::CHANGE, $page))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $parts = InPlace::parts((string) $this->get(self::PAGE, InPlace::read(ShowAnnouncement::CHANGE))->assertOk()->getContent(), ShowAnnouncement::CHANGE);
        $this->call('DELETE', self::PAGE, ['etag' => self::TAG], [], [], InPlace::pressed(ShowAnnouncement::CHANGE, $page))->assertRedirect($page);
        $refused = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowAnnouncement::CHANGE))->assertOk()->getContent(), 'announcementActions');

        $this->assertSame([self::TAG, self::TAG], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $this->api->callsTo('DELETE', self::API)));
        $this->assertStringContainsString('Ended', $parts['announcementHead']);
        $this->assertStringContainsString('data-testid="retiredAt"', $parts['announcementActions']);
        $this->assertMatchesRegularExpression('#data-testid="retireAnnouncement".*Someone changed this since you opened it\.#s', $refused);
    }

    /**
     * The form of a new announcement as it is sent: Starts as it was drawn, an end a week on, Everyone,
     * both channels, one shared place and the same place as a persistent place ticked.
     *
     * @return array<string, mixed>
     */
    private static function typed(): array
    {
        $general = (new AnnouncementPlace(A::id('chat'), 'C0001', '#general', 'Sample chat'))->value();

        return [
            'title' => 'Shop closed Saturday', 'body' => "The shop is closed for a *clean-up*.\n- Bring gloves", 'idempotencyKey' => self::KEY,
            'startsAt' => self::NOW_TYPED, 'startsAtShown' => self::NOW_TYPED, 'endsAt' => self::ENDS_TYPED, 'websiteVisibility' => 'everyone',
            'channels' => ['email' => '1', 'text' => '1'], 'places' => [$general], 'persistentPlaces' => [$general],
        ];
    }

    /**
     * An announcement as its reads answer it, for a reader of broadcasts: current, posted by a person, shown on
     * the homes alone.
     *
     * @param  array<string, mixed>  $fields  Fields to change.
     * @return array<string, mixed>
     */
    private static function announcement(array $fields = []): array
    {
        return [
            'id' => self::NOTICE, 'etag' => self::TAG, 'title' => 'Shop closed Saturday', 'body' => 'The shop is closed for a *clean-up*.', 'status' => 'current',
            'startsAt' => A::MOMENT, 'endsAt' => self::ENDS_AT, 'websiteVisibility' => 'signedIn', 'postedAt' => A::MOMENT, 'postedBy' => A::personSummary('poster', 'Sample Poster'), 'postedByIntegrationKeyId' => null,
            'broadcastId' => null, 'retiredAt' => null, 'persistentPlaces' => [],
            ...$fields,
        ];
    }

    /**
     * A message transport as listMessageTransports answers it.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $name  Its name.
     * @param  list<string>  $channels  The channels it carries now.
     * @return array<string, mixed>
     */
    private static function transport(string $word, string $name, array $channels): array
    {
        return ['etag' => '"r7c1e0d9b8a7f6e5d4c3b2a1908f7e6d5"', 'pluginId' => A::id($word), 'name' => $name, 'channels' => $channels];
    }

    /**
     * A shared place as listSharedPlaces answers it.
     *
     * @param  string  $place  Its id.
     * @param  string  $name  Its name.
     * @param  ?int  $persistentMost  The most characters it holds as a persistent place; null where it is not one.
     * @return array<string, mixed>
     */
    private static function place(string $place, string $name, ?int $persistentMost = null): array
    {
        return ['etag' => '"r3b2a1908f7e6d5c4b3a29180f7e6d5c4"', 'place' => $place, 'name' => $name, 'persistentMost' => $persistentMost];
    }

    /**
     * A persistent place as readAnnouncement answers it.
     *
     * @param  string  $place  Its id.
     * @param  string  $name  Its name.
     * @param  string  $state  Where the announcement stands there.
     * @param  ?string  $waitingFor  What a waiting one waits for.
     * @param  ?string  $failureReason  Why a failed one failed.
     * @param  bool  $changedInBetween  Whether someone changed the place.
     * @return array<string, mixed>
     */
    private static function persistent(string $place, string $name, string $state, ?string $waitingFor = null, ?string $failureReason = null, bool $changedInBetween = false): array
    {
        return ['pluginId' => A::id('chat'), 'place' => $place, 'name' => $name, 'state' => $state, 'waitingFor' => $waitingFor, 'failureReason' => $failureReason, 'changedInBetween' => $changedInBetween];
    }

    /**
     * The broadcast that sent an announcement, as readBroadcast answers it: sending by email, its two shared
     * places one sent and one waiting.
     *
     * @return array<string, mixed>
     */
    private static function broadcast(): array
    {
        return [
            'id' => A::id('broadcast'), 'etag' => '"r943c7bdb5fd4a29432336e66989c2918"', 'name' => 'Shop closed Saturday', 'status' => 'sending', 'channels' => ['email', 'chatChannel'],
            'longVersion' => ['subject' => 'Shop closed Saturday', 'body' => 'The shop is closed for a *clean-up*.'], 'shortVersion' => ['body' => "Shop closed Saturday\n\nThe shop is closed."],
            'lists' => [['id' => A::id('everyone'), 'etag' => '"r470e8e2fa7f2d88e2b7dfebafcb2011d"', 'name' => 'Members in good standing']],
            'sharedPlaces' => [['pluginId' => A::id('chat'), 'place' => 'C0001', 'name' => '#general', 'state' => 'sent'], ['pluginId' => A::id('chat'), 'place' => 'C0002', 'name' => null, 'state' => 'waiting']],
            'sendAt' => A::MOMENT, 'sendOrderedBy' => A::personSummary('poster', 'Sample Poster'), 'startedAt' => A::MOMENT, 'finishedAt' => null, 'canceledAt' => null,
            'results' => [['channel' => 'email', 'recipients' => 412, 'waiting' => 109, 'sent' => 300, 'delivered' => 290, 'bounced' => 4, 'complained' => 1, 'failed' => 3, 'unsubscribed' => 2]],
            'createdAt' => A::MOMENT, 'recipientCounts' => null, 'announcementId' => null,
        ];
    }
}
