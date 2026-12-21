<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Announcements;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Announcements\AnnouncementDestination;
use App\Http\Controllers\Admin\Announcements\AnnouncementWords;
use App\Http\Controllers\Admin\Announcements\ShowAnnouncement;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\Lists\ListUrl;
use App\Support\Kit\NoPermission;
use Dom\HTMLDocument;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The announcement screens (docs/design.md MSG-12, ADM-1), with the client faked, so nothing is posted or sent
 * anywhere: the menu entry and who is offered it; the list with its columns and its status filter, its rows
 * leading to the pages with the list's address; New announcement, a page under the record head with Back
 * alone and Post, its Starts, Ends and Website, its ticks from the transports, their destinations and their
 * pinned destinations, a transport whose destinations cannot be read, and transports that cannot be read; the review,
 * a page of its own, which says when and names each tick and calls nothing, a fault in Starts or Ends drawn on
 * the New page, and a review posted by a person who may not post; the post, sent with the form's one key, the
 * same on every press, again after the dialog that confirms it is you drawn over the New page, the dialog
 * cancelled, and refused on the New page; the announcement's page, which is its form, with where it went and
 * each pinned destination's state, stepping through the list; its Save with its moments, its version tag, a form
 * sent unchanged, the dialog, an ended one and a stale save; Delete in More; and each control drawn disabled for
 * a person who may not post or change announcements, or left out because it has ended.
 */
final class AnnouncementsScreensTest extends AdminScreenTestCase
{
    private const string NOTICE = 'NoticeNo';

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

    public function test_the_menu_offers_announcements_in_alphabetical_order_to_a_person_who_may_read_broadcasts(): void
    {
        $this->signInHolding(['messages.broadcast.view', 'messages.directorySync.view']);
        $this->api->respond('GET', '/api/v1/announcements', 200, A::list([]));

        $offered = $this->get('/admin/announcements')->assertOk();

        self::assertMenuOffers($offered, 'Announcements');
        $offered->assertSeeInOrder(['<span class="nav-link-title">Announcements</span>', '<span class="nav-link-title">Broadcasts</span>', '<span class="nav-link-title">Directory sync</span>'], false);
        self::assertMenuEntryIn($offered, 'Announcements', 'Communications');
    }

    public function test_the_menu_offers_announcements_to_a_person_who_may_not_read_broadcasts_since_their_list_is_public(): void
    {
        $this->signInHolding(['messages.mailingList.view']);
        $this->api->respond('GET', '/api/v1/announcements', 200, A::list([]));

        self::assertMenuOffers($this->get('/admin/announcements')->assertOk(), 'Announcements');
    }

    public function test_the_status_filter_is_drawn_disabled_for_a_person_who_may_not_read_every_broadcast_and_sends_nothing(): void
    {
        $this->signInHolding(['messages.mailingList.view']);
        $this->api->respond('GET', '/api/v1/announcements', 200, A::list([]));

        $html = (string) $this->get('/admin/announcements')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<button[^>]*disabled[^>]*title="'.preg_quote(NoPermission::WORDS, '#').'"[^>]*data-testid="pill-status"#', $html, 'The filter is drawn disabled with the kit\'s words.');
        $this->assertSame(['limit' => '50', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/announcements')[0]['query']);
    }

    public function test_the_list_names_each_announcement_with_its_start_end_and_status_and_is_filtered_by_status(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->respond('GET', '/api/v1/announcements', 200, A::list([
            self::announcement(['id' => A::id('soon'), 'title' => 'Open house', 'status' => 'scheduled', 'startsAt' => '2030-01-20T18:00:00Z', 'endsAt' => '2030-01-27T18:00:00Z']),
            self::announcement(['id' => A::id('sent'), 'title' => 'Shop closed Saturday', 'websiteVisibility' => 'everyone', 'broadcastId' => A::id('broadcast')]),
            self::announcement(['id' => A::id('old'), 'title' => 'Old news', 'status' => 'ended', 'retiredAt' => A::MOMENT]),
        ], 'nextAnnouncements'));
        $this->api->respond('GET', '/api/v1/announcements', 200, A::list([]));

        $page = $this->get('/admin/announcements')->assertOk();
        $filtered = $this->get('/admin/announcements?status=ended')->assertOk();

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['<th scope="col">Title</th>', '<th scope="col">Starts</th>', '<th scope="col">Ends</th>', '<th scope="col">Status</th>'], false);
        $page->assertSeeInOrder(['Open house', '20 Jan 2030, 18:00', '27 Jan 2030, 18:00', 'Scheduled', 'Shop closed Saturday', '15 Jan 2030, 09:30', '22 Jan 2030, 09:30', 'Current', 'Old news', 'Ended']);
        $page->assertDontSee('Sample Poster')->assertDontSee('<th scope="col">Posted</th>', false)->assertDontSee('<th scope="col">Where</th>', false);
        $page->assertSee('href="http://localhost/admin/announcements/'.A::id('sent').'?'.ListUrl::FIELD.'=%2Fadmin%2Fannouncements"', false);
        $page->assertSee('cursor=nextAnnouncements', false);
        $page->assertSee('href="http://localhost/admin/announcements/new" data-testid="newAnnouncement">New announcement</a>', false);
        $filtered->assertSee('No announcements');
        $this->assertSame(['status' => 'ended', 'limit' => '50', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/announcements')[1]['query']);
    }

    public function test_new_announcement_is_drawn_disabled_for_a_person_who_may_not_post_them(): void
    {
        $this->signInHolding(['messages.broadcast.view']);
        $this->api->respond('GET', '/api/v1/announcements', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/messageTransports', 200, A::list([]));

        self::assertControlDisabled($this->get('/admin/announcements')->assertOk(), 'newAnnouncement');
        $page = (string) $this->get('/admin/announcements/new')->assertOk()->getContent();

        InPlace::assertDisabledIn(InPlace::part($page, 'announcementNewHead'), 'save');
        $this->assertMatchesRegularExpression('#<fieldset disabled class="mh-record__fields">#', $page, 'The fields are drawn disabled.');
        $this->assertStringContainsString('data-testid="announcementNoPermission">'.NoPermission::WORDS.'</div>', $page);
    }

    public function test_the_form_asks_starts_filled_with_now_ends_and_the_website_and_offers_each_channel_place_and_persistent_place(): void
    {
        $this->signInHolding(self::ALL);
        $this->travelTo(new \DateTimeImmutable('2030-01-15T09:30:42Z'));
        $this->api->respond('GET', '/api/v1/messageTransports', 200, A::list([
            self::transport('mail', 'Sample mail', ['email', 'text']),
            self::transport('chat', 'Sample chat', ['chatChannel']),
            self::transport('plain', 'Sample chat three', ['chatChannel']),
            self::transport('down', 'Sample chat two', ['chatChannel']),
        ]));
        $this->api->respond('GET', '/api/v1/messageTransports/'.A::id('chat').'/destinations', 200, A::list([self::destination('C0001', '#general', 250), self::destination('C0002', '#shop-news')]));
        $this->api->respond('GET', '/api/v1/messageTransports/'.A::id('plain').'/destinations', 200, A::list([self::destination('C0003', '#random')]));
        $this->api->respond('GET', '/api/v1/messageTransports/'.A::id('down').'/destinations', 503, A::refusal('unavailable', 'The chat service did not answer. Try again in a minute.'));

        $page = $this->get('/admin/announcements/new')->assertOk();
        $html = (string) $page->getContent();

        self::assertAdminPage($page);
        $head = InPlace::part($html, 'announcementNewHead');
        $this->assertStringContainsString('href="http://localhost/admin/announcements" title="Back to Announcements" data-testid="back"', $head, 'Back alone leads to Announcements.');
        $this->assertMatchesRegularExpression('#form="announcementNewForm"[^>]*data-testid="save">Post</button>#', $head);
        $this->assertStringNotContainsString('data-testid="discard"', $head, 'A new record\'s page has no Discard.');
        $this->assertMatchesRegularExpression('#<form id="announcementNewForm"[^>]*action="http://localhost/admin/announcements/review" data-mh-page#', $html);
        $this->assertStringNotContainsString('mh-modal-page', $html, 'It is a page, not a modal.');
        $page->assertSeeInOrder(['New announcement', 'Nothing is posted or sent until you confirm.', 'Title', 'Body', '*text*', 'Starts', 'Ends', 'Website', 'Everyone', 'Signed in only', 'Send to',
            'Sample mail', 'Email: members in good standing', 'Text: members who agreed to texts',
            'Sample chat', '#general', '#shop-news', 'Pinned destinations', '#general description (added after what it holds, 250 characters in all)',
            'Sample chat three', '#random', 'Sample chat two', 'The chat service did not answer. Try again in a minute.'], false);
        $page->assertDontSee('Homepage')->assertDontSee('tickWebsite', false)->assertDontSee('file:id', false);
        $this->assertSame(1, substr_count($html, 'Pinned destinations'), 'A transport that lists no pinned destination draws no such heading.');
        $this->assertMatchesRegularExpression('#type="datetime-local" class="form-control" id="announcement-startsAt" name="startsAt"\s+value="'.self::NOW_TYPED.'"#', $html);
        $this->assertStringContainsString('<input type="hidden" name="startsAtShown" value="'.self::NOW_TYPED.'">', $html);
        $this->assertMatchesRegularExpression('#id="announcement-endsAt" name="endsAt"\s+value=""[^>]*required#', $html);
        $this->assertMatchesRegularExpression('#name="websiteVisibility" value="signedIn" checked#', $html);
        $this->assertDoesNotMatchRegularExpression('#name="websiteVisibility" value="everyone" checked#', $html);
        $this->assertStringContainsString('name="channels[email]" value="1"', $html);
        $this->assertStringContainsString('name="destinations[]" value="'.e((new AnnouncementDestination(A::id('chat'), 'C0002', '#shop-news', 'Sample chat'))->value()).'"', $html);
        $this->assertStringContainsString('name="pinnedDestinations[]" value="'.e((new AnnouncementDestination(A::id('chat'), 'C0001', '#general', 'Sample chat'))->value()).'"', $html);
        $this->assertSame(1, substr_count($html, 'name="pinnedDestinations[]"'));
        $this->assertSame(1, preg_match_all('/name="idempotencyKey" value="[0-9a-f]{32}"/', $html), 'The form carries one key.');
    }

    public function test_the_form_offers_every_page_of_a_transport_s_destinations(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->respond('GET', '/api/v1/messageTransports', 200, A::list([self::transport('chat', 'Sample chat', ['chatChannel'])]));
        $path = '/api/v1/messageTransports/'.A::id('chat').'/destinations';
        $this->api->respond('GET', $path, 200, A::list([self::destination('C0001', '#general')], 'second-page'));
        $this->api->respond('GET', $path, 200, A::list([self::destination('C0251', '#after-the-first-page')]));

        $html = (string) $this->get('/admin/announcements/new')->assertOk()->getContent();

        $this->assertStringContainsString('#general', $html);
        $this->assertStringContainsString('#after-the-first-page', $html);
        $this->assertSame([null, 'second-page'], array_map(static fn (array $call): mixed => $call['query']['cursor'] ?? null, $this->api->callsTo('GET', $path)));
    }

    public function test_where_the_transports_cannot_be_read_the_form_says_so_and_still_asks_the_rest(): void
    {
        $this->signInHolding(['messages.broadcast.view', 'messages.broadcast.send', 'messages.announcement.create', 'messages.announcement.delete', 'messages.announcement.edit', 'messages.broadcast.cancelSend']);
        $this->api->respond('GET', '/api/v1/messageTransports', 403, A::refusal('permissionMissing', 'You can\'t see the message transports.', permission: 'messages.messageTransport.view'));

        $page = $this->get('/admin/announcements/new')->assertOk();

        $page->assertSeeInOrder(['Starts', 'Ends', 'Website', 'You can&#039;t see the message transports.'], false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/messageTransports/'.A::id('chat').'/destinations'));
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
        $page->assertDontSee('homepage')->assertDontSee('mh-modal-page', false);
        $later->assertSeeInOrder(['It is shown from 16 Jan 2030, 18:00 UTC until 22 Jan 2030, 09:30 UTC.', 'It is shown on the website to everyone signed in.']);
        $page->assertSee('<input type="hidden" name="idempotencyKey" value="'.self::KEY.'">', false);
        $page->assertSee('action="http://localhost/admin/announcements/new" data-mh-page', false);
        $page->assertSee('data-testid="reviewPost">Post</button>', false)->assertSee('name="press" value="back"', false);
        $page->assertSee('<input type="hidden" name="channels[text]" value="1">', false);
        $page->assertSee('<input type="hidden" name="endsAt" value="'.self::ENDS_TYPED.'">', false);
        $page->assertSee('<input type="hidden" name="websiteVisibility" value="everyone">', false);
        $page->assertSee('name="pinnedDestinations[]"', false);
        $this->assertSame([], array_filter(array_slice($this->api->calls, $calls), static fn (array $call): bool => str_contains($call['path'], 'announcements') || str_contains($call['path'], 'messageTransports')), 'The review asks nothing of the API.');
    }

    public function test_an_empty_ends_or_a_moment_that_cannot_be_read_is_drawn_on_the_form_with_what_was_typed_and_no_confirm(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->fallback('GET', '/api/v1/messageTransports', 200, A::list([]));
        $form = url('/admin/announcements/new');

        $this->from($form)->post('/admin/announcements/review', [...self::typed(), 'endsAt' => ''])->assertRedirect($form);
        $noEnd = (string) $this->get($form)->assertOk()->getContent();
        $this->from($form)->post('/admin/announcements/review', [...self::typed(), 'startsAt' => 'Saturday'])->assertRedirect($form);
        $unread = (string) $this->get($form)->assertOk()->getContent();
        $this->post('/admin/announcements/new', [...self::typed(), 'endsAt' => ''])->assertRedirect($form);

        $this->assertMatchesRegularExpression('#class="form-control is-invalid" id="announcement-endsAt".*Give the date and time it ends\.#s', $noEnd);
        $this->assertStringContainsString('value="Shop closed Saturday"', $noEnd);
        $this->assertStringContainsString('name="idempotencyKey" value="'.self::KEY.'"', $noEnd, 'The form keeps its key.');
        $this->assertStringContainsString('data-mh-record-changed', InPlace::part($noEnd, 'announcementNewHead'));
        $this->assertStringNotContainsString('Post this announcement?', $noEnd);
        $this->assertMatchesRegularExpression('#class="form-control is-invalid" id="announcement-startsAt" name="startsAt"\s+value="Saturday"#', $unread);
        $this->assertStringContainsString('Give a date and a time, or leave it empty.', $unread);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/announcements'), 'Nothing is posted.');
    }

    public function test_a_post_sends_every_tick_once_with_the_forms_key_leaves_an_unchanged_start_out_and_a_second_press_repeats_it(): void
    {
        $this->signInHolding(self::ALL);
        $this->travelTo(new \DateTimeImmutable(A::MOMENT));
        $review = url('/admin/announcements/review');
        $this->api->respond('POST', '/api/v1/announcements', 201, self::announcement(['websiteVisibility' => 'everyone', 'broadcastId' => A::id('broadcast')]));
        $this->api->respond('POST', '/api/v1/announcements', 201, self::announcement(['websiteVisibility' => 'everyone', 'broadcastId' => A::id('broadcast')]));
        $this->api->respond('POST', '/api/v1/announcements', 201, self::announcement(['websiteVisibility' => 'everyone', 'broadcastId' => A::id('broadcast')]));

        $this->from($review)->post('/admin/announcements/new', self::typed())->assertRedirect(url(self::PAGE))->assertSessionMissing(AdminFeedback::DONE);
        $this->travelTo(new \DateTimeImmutable('2030-01-15T21:10:07Z'));
        $this->from($review)->post('/admin/announcements/new', self::typed())->assertRedirect(url(self::PAGE));
        // Back to the review and press again, or a reload of the review that sends its form again: the same fields, the same key.
        $this->from($review)->post('/admin/announcements/new', self::typed())->assertRedirect(url(self::PAGE));

        $calls = $this->api->callsTo('POST', '/api/v1/announcements');
        $this->assertSame([
            'title' => 'Shop closed Saturday', 'body' => "The shop is closed for a *clean-up*.\n- Bring gloves",
            'endsAt' => self::ENDS_AT, 'websiteVisibility' => 'everyone', 'channels' => ['email', 'text'],
            'destinations' => [['pluginId' => A::id('chat'), 'destination' => 'C0001']],
            'pinnedDestinations' => [['pluginId' => A::id('chat'), 'destination' => 'C0001']],
        ], $calls[0]['body']);
        $this->assertSame([self::KEY, self::KEY, self::KEY], array_map(static fn (array $call): ?string => $call['headers']['Idempotency-Key'] ?? null, $calls), 'Every press sends the same key, so the server posts once.');
        $this->assertSame($calls[0]['body'], $calls[1]['body']);
        $this->assertSame($calls[0]['body'], $calls[2]['body']);
    }

    public function test_the_key_the_new_page_draws_is_carried_by_the_review_into_every_post(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->fallback('GET', '/api/v1/messageTransports', 200, A::list([]));
        $this->api->fallback('POST', '/api/v1/announcements', 201, self::announcement());
        $review = url('/admin/announcements/review');

        $keyOf = static fn (string $html): string => preg_match('/name="idempotencyKey" value="([^"]+)"/', $html, $found) === 1 ? $found[1] : '';
        $drawn = $keyOf((string) $this->get('/admin/announcements/new')->assertOk()->getContent());
        $carried = $keyOf((string) $this->post('/admin/announcements/review', [...self::typed(), 'idempotencyKey' => $drawn])->assertOk()->getContent());
        $this->from($review)->post('/admin/announcements/new', [...self::typed(), 'idempotencyKey' => $carried])->assertRedirect(url(self::PAGE));
        // A second press of Post, as a double click or a reload of the review sends it.
        $this->from($review)->post('/admin/announcements/new', [...self::typed(), 'idempotencyKey' => $carried])->assertRedirect(url(self::PAGE));

        $this->assertNotSame('', $drawn, 'The New page draws its key.');
        $this->assertNotSame(self::KEY, $drawn);
        $this->assertSame([$drawn, $drawn], array_map(static fn (array $call): ?string => $call['headers']['Idempotency-Key'] ?? null, $this->api->callsTo('POST', '/api/v1/announcements')),
            'Each post sends the key the New page drew, so the server posts once.');
    }

    public function test_a_post_with_a_changed_start_and_no_tick_sends_the_start_and_no_channel_or_place(): void
    {
        $this->signInHolding(self::ALL, 'America/New_York');
        $this->api->respond('POST', '/api/v1/announcements', 201, self::announcement());

        $this->post('/admin/announcements/new', ['title' => 'Open late', 'body' => 'Open until ten.', 'idempotencyKey' => self::KEY,
            'startsAt' => '2030-01-16T18:00', 'startsAtShown' => self::NOW_TYPED, 'endsAt' => self::ENDS_TYPED])->assertRedirect(url(self::PAGE));

        $this->assertSame(['title' => 'Open late', 'body' => 'Open until ten.', 'endsAt' => '2030-01-22T14:30:00Z', 'websiteVisibility' => 'signedIn', 'startsAt' => '2030-01-16T23:00:00Z'],
            $this->api->callsTo('POST', '/api/v1/announcements')[0]['body'], 'Each moment is read in the organization\'s time.');
    }

    public function test_back_from_the_confirm_posts_nothing_and_draws_the_form_with_what_was_typed_and_the_same_key(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->respond('GET', '/api/v1/messageTransports', 200, A::list([self::transport('mail', 'Sample mail', ['email', 'text']), self::transport('chat', 'Sample chat', ['chatChannel'])]));
        $this->api->respond('GET', '/api/v1/messageTransports/'.A::id('chat').'/destinations', 200, A::list([self::destination('C0001', '#general', 250), self::destination('C0002', '#shop-news')]));

        $form = (string) $this->post('/admin/announcements/new', [...self::typed(), 'startsAt' => '2030-01-16T18:00', 'press' => 'back'])->assertOk()->getContent();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/announcements'));
        $this->assertStringContainsString('data-testid="announcementForm"', $form, 'The New page is drawn again.');
        $this->assertStringContainsString('name="idempotencyKey" value="'.self::KEY.'"', $form);
        $this->assertStringContainsString('value="Shop closed Saturday"', $form);
        $this->assertMatchesRegularExpression('#name="startsAt"\s+value="2030-01-16T18:00"#', $form);
        $this->assertStringContainsString('<input type="hidden" name="startsAtShown" value="'.self::NOW_TYPED.'">', $form);
        $this->assertMatchesRegularExpression('#name="endsAt"\s+value="'.self::ENDS_TYPED.'"#', $form);
        $this->assertStringContainsString('name="websiteVisibility" value="everyone" checked', $form);
        $this->assertStringContainsString('name="channels[text]" value="1" checked', $form);
        $this->assertMatchesRegularExpression('#C0001[^>]*" checked data-testid="tickPlace"#', $form);
        $this->assertMatchesRegularExpression('#C0001[^>]*" checked data-testid="tickPin"#', $form);
        $this->assertDoesNotMatchRegularExpression('#C0002[^>]*" checked#', $form);
    }

    public function test_the_post_is_sent_again_after_the_dialog_that_confirms_it_is_you_once_with_the_same_key(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->fallback('GET', '/api/v1/messageTransports', 200, A::list([]));
        $this->scriptReauthentication('POST', '/api/v1/announcements', 201, self::announcement());
        $typed = ['title' => 'Open late', 'body' => 'Open until ten.', 'idempotencyKey' => self::KEY, 'endsAt' => self::ENDS_TYPED, 'channels' => ['email' => '1']];

        // The review is a page of its own, posted to, so its address is the Referer a browser sends with Post.
        $this->from(url('/admin/announcements/review'))->post('/admin/announcements/new', $typed)->assertRedirect(url('/admin/announcements/new'));
        $this->get('/admin/announcements/new')->assertOk()->assertSee('data-testid="confirmDialog"', false)->assertSee('data-testid="announcementForm"', false);
        $sendTo = session(Reauthentications::DIALOG_KEY.'.sendTo');
        $this->assertSame('/admin/announcements/new', $sendTo, 'The dialog is drawn over the New page, and its answer goes to that address.');
        $this->from(url('/admin/announcements/new'))->post($sendTo, $this->confirmed())->assertRedirect(url(self::PAGE))->assertSessionMissing(AdminFeedback::DONE);

        $begun = $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body'];
        $this->assertSame(['operationId' => 'postAnnouncement', 'pathParameters' => []], $begun);
        $calls = $this->api->callsTo('POST', '/api/v1/announcements');
        $this->assertSame([self::KEY, self::KEY], array_map(static fn (array $call): ?string => $call['headers']['Idempotency-Key'] ?? null, $calls));
        $this->assertSame($calls[0]['body'], $calls[1]['body']);
    }

    public function test_each_refusal_of_the_post_goes_back_to_the_form_in_the_servers_words_with_what_was_typed_and_ticked(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->fallback('GET', '/api/v1/messageTransports', 200, A::list([self::transport('mail', 'Sample mail', ['email', 'text']), self::transport('chat', 'Sample chat', ['chatChannel'])]));
        $this->api->fallback('GET', '/api/v1/messageTransports/'.A::id('chat').'/destinations', 200, A::list([self::destination('C0001', '#general', 250)]));
        $refusals = [
            [422, A::refusal('unknownReference', 'Sample chat does not list that destination now.', ['pinnedDestinations.0.destination' => 'Choose a destination the chat service lists.'])],
            [422, A::refusal('settingsNeeded', 'An email to every member needs settings that are not set yet. Set them first.')],
            [400, A::refusal('invalidArgument', 'The announcement cannot be posted as it is.', ['endsAt' => 'The end must come after the start.'])],
        ];
        foreach ($refusals as [$status, $refusal]) {
            $this->api->respond('POST', '/api/v1/announcements', $status, $refusal);
        }

        $drawn = [];
        foreach ($refusals as $ignored) {
            $this->from(url('/admin/announcements/review'))->post('/admin/announcements/new', self::typed())->assertRedirect(url('/admin/announcements/new'));
            $drawn[] = (string) $this->get('/admin/announcements/new')->assertOk()->getContent();
        }

        foreach ($refusals as $index => [$status, $refusal]) {
            $this->assertMatchesRegularExpression('#data-testid="announcementRefused".*'.preg_quote(htmlspecialchars($refusal['error']['message'], ENT_QUOTES), '#').'#s', $drawn[$index]);
            $this->assertStringContainsString('value="Shop closed Saturday"', $drawn[$index]);
            $this->assertStringContainsString('name="idempotencyKey" value="'.self::KEY.'"', $drawn[$index]);
            $this->assertStringContainsString('name="websiteVisibility" value="everyone" checked', $drawn[$index]);
            $this->assertMatchesRegularExpression('#C0001[^>]*" checked data-testid="tickPlace"#', $drawn[$index]);
            $this->assertMatchesRegularExpression('#C0001[^>]*" checked data-testid="tickPin"#', $drawn[$index]);
        }
        $this->assertStringContainsString('The end must come after the start.', $drawn[2]);
        $this->assertMatchesRegularExpression('#class="form-control is-invalid" id="announcement-endsAt"#', $drawn[2]);
        $this->assertCount(3, $this->api->callsTo('POST', '/api/v1/announcements'), 'Each press is sent once, and nothing more.');
    }

    public function test_the_page_is_its_form_under_the_head_with_where_it_went_after_it_and_delete_in_more(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->respond('GET', self::API, 200, self::announcement(['websiteVisibility' => 'everyone', 'broadcastId' => A::id('broadcast'),
            'body' => "# Clean-up\nThe shop is closed for a *clean-up*.",
            'pinnedDestinations' => [self::persistent('C0001', '#general', 'shown')]]));
        $this->api->respond('GET', '/api/v1/broadcasts/'.A::id('broadcast'), 200, self::broadcast());

        $page = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $head = InPlace::part($page, 'announcementHead');
        $this->assertStringContainsString('Shop closed Saturday', $head);
        $this->assertMatchesRegularExpression('#data-testid="status">Current<.*Posted <time[^>]*>15 Jan 2030, 09:30 UTC</time>\s*by Sample Poster#s', $head);
        $this->assertMatchesRegularExpression('#href="\#announcementSection"[^>]*>Announcement<.*href="\#whereSection"[^>]*>Where it went<#s', $head, 'The head links to both sections.');
        $this->assertStringContainsString('href="http://localhost/admin/announcements" title="Back to Announcements" data-testid="back"', $head, 'Opened any other way, Back alone leads to Announcements.');
        $this->assertStringContainsString('form="announcementForm"', $head);
        $this->assertStringContainsString('Delete Shop closed Saturday?', $head, 'Delete is in More.');
        $this->assertStringContainsString(AnnouncementWords::RETIRE, $head);
        $form = InPlace::part($page, 'announcementDetails');
        $this->assertMatchesRegularExpression('#<form id="announcementForm"[^>]*action="http://localhost'.self::PAGE.'"[^>]*data-mh-target="'.ShowAnnouncement::SAVE.'"#', $form);
        $this->assertStringContainsString('<input type="hidden" name="_method" value="PATCH">', $form);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', $form);
        $this->assertStringContainsString('value="Shop closed Saturday"', $form);
        $this->assertMatchesRegularExpression('#name="body" rows="8"[^>]*>\# Clean-up\nThe shop is closed for a \*clean-up\*\.</textarea>#', $form);
        $this->assertMatchesRegularExpression('#name="startsAt"\s+value="'.self::NOW_TYPED.'"[^>]*disabled#', $form, 'A current one has started.');
        $this->assertMatchesRegularExpression('#name="endsAt"\s+value="'.self::ENDS_TYPED.'"#', $form);
        $this->assertStringContainsString('name="websiteVisibility" value="everyone" checked', $form);
        $this->assertStringNotContainsString('type="checkbox"', $form, 'Where it went is not a field: its ticks are fixed.');
        $this->assertStringNotContainsString('<em>clean-up</em>', $page, 'No copy of the body is drawn beside its field.');
        $this->assertStringNotContainsString('data-testid="editAnnouncement"', $page, 'The fields are open: there is no Edit.');
        $where = InPlace::part($page, 'announcementWhere');
        $this->assertStringNotContainsString('data-mh-read-again', $where, 'Where it went does not read itself again.');
        $this->assertStringNotContainsString('data-mh-read-again', $page);
        $this->assertMatchesRegularExpression('#Where it went.*Email.*300 of 412 sent, 3 failed.*\#general.*Sent.*C0002.*Waiting.*\#general description.*badge bg-success-lt[^>]*>Shown<.*Sending#s', $where);
        $this->assertStringNotContainsString('Starts', $where, 'Starts, Ends and Website are fields, not facts drawn again.');
        $this->assertStringNotContainsString('C0001', $where, 'A destination with a name shows its name, not its id.');
        $this->assertStringContainsString('href="http://localhost/admin/broadcasts/'.A::id('broadcast').'"', $where);
        $this->assertSame(1, substr_count($page, '>Where it went</h2>'), 'The section is one card of its own name, drawn once.');
    }

    public function test_each_persistent_places_state_is_said_in_words(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->respond('GET', self::API, 200, self::announcement(['pinnedDestinations' => [
            self::persistent('P1', '#a', 'waiting', 'start'),
            self::persistent('P2', '#b', 'waiting', 'room'),
            self::persistent('P3', '#c', 'waiting', 'plugin'),
            self::persistent('P4', '#d', 'waiting', 'nextRun'),
            self::persistent('P5', '#e', 'takenDown'),
            self::persistent('P6', '#f', 'failed', null, 'The channel is archived.'),
            self::persistent('P7', '#g', 'shown', null, null, true),
        ]]));
        $this->api->respond('GET', self::API, 200, self::announcement(['pinnedDestinations' => [self::persistent('P4', '#d', 'waiting', 'nextRun', null, true)]]));

        $where = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'announcementWhere');
        $changed = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'announcementWhere');

        $this->assertMatchesRegularExpression('#\#a description.*>Waiting for the start<.*\#b description.*>No room in the destination<.*\#c description.*>Waiting: the plugin is off<.*\#d description.*>Waiting<.*\#e description.*>Taken down<.*'
            .'\#f description.*badge bg-danger-lt[^>]*>Failed: The channel is archived\.<.*\#g description.*badge bg-warning-lt[^>]*>Changed by someone; left as it is<#s', $where);
        $this->assertStringContainsString('>'.AnnouncementWords::CHANGED.'<', $changed);
        $this->assertStringNotContainsString('>Waiting<', $changed, 'A destination someone changed says so, not that it waits.');
    }

    public function test_where_nothing_was_sent_the_page_reads_no_broadcast(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->respond('GET', self::API, 200, self::announcement());

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSee('Signed in only')->assertDontSee('Open the broadcast');
        $this->assertSame([], array_filter($this->api->calls, static fn (array $call): bool => str_starts_with($call['path'], '/api/v1/broadcasts')));
    }

    public function test_the_fields_save_and_delete_are_drawn_disabled_without_the_permission_and_an_ended_one_has_no_save_and_no_more(): void
    {
        $this->signInHolding(['messages.broadcast.view']);
        $this->api->respond('GET', self::API, 200, self::announcement());
        $this->api->respond('GET', self::API, 200, self::announcement(['status' => 'ended', 'retiredAt' => '2030-01-18T12:00:00Z']));
        $this->api->respond('GET', self::API, 200, self::announcement(['status' => 'ended']));

        $page = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $retired = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $ended = (string) $this->get(self::PAGE)->assertOk()->getContent();

        InPlace::assertDisabledIn(InPlace::part($page, 'announcementHead'), 'save');
        InPlace::assertDisabledIn(InPlace::part($page, 'announcementHead'), 'retireAnnouncement');
        $this->assertMatchesRegularExpression('#<fieldset disabled data-testid="announcementFields">\s*<div class="form-hint mb-3" data-testid="announcementNoPermission">'.preg_quote(NoPermission::WORDS, '#').'</div>#', $page);
        foreach ([$retired, $ended] as $over) {
            $head = InPlace::part($over, 'announcementHead');
            $this->assertStringNotContainsString('data-testid="save"', $head, 'An ended one has no Save.');
            $this->assertStringNotContainsString('retireAnnouncement', $head, 'Delete does not apply to an ended one.');
            $this->assertStringContainsString('<fieldset disabled data-testid="announcementFields">', $over);
        }
        $this->assertMatchesRegularExpression('#data-testid="retiredAt">Retired <time datetime="2030-01-18T12:00:00Z">18 Jan 2030, 12:00 UTC</time>\s*\.#', $retired);
        $this->assertMatchesRegularExpression('#data-testid="endedAt">Ended <time datetime="2030-01-22T09:30:00Z">22 Jan 2030, 09:30 UTC</time>\s*\.#', $ended);
        $this->assertControlsDisabledNotLeftOut(self::PAGE, [PermissionKey::MessagesBroadcastView], function (): void {
            $this->api->respond('GET', self::API, 200, self::announcement());
        }, ['discard', 'discardItem']);
    }

    public function test_save_of_a_scheduled_one_sends_a_changed_start_the_end_and_the_website_with_the_version_tag_and_redraws_the_page_in_place(): void
    {
        $this->signInHolding(self::ALL);
        $scheduled = self::announcement(['status' => 'scheduled', 'startsAt' => '2030-01-16T18:00:00Z']);
        $this->api->respond('GET', self::API, 200, $scheduled);
        $this->api->respond('PATCH', self::API, 200, self::announcement(['title' => 'Shop closed Sunday']));
        $this->api->respond('GET', self::API, 200, self::announcement(['title' => 'Shop closed Sunday']));
        $page = url(self::PAGE).'?'.self::kept();

        $form = (string) $this->get(self::PAGE.'?'.self::kept())->assertOk()->getContent();
        $this->call('PATCH', self::PAGE.'?'.self::kept(), ['etag' => self::TAG, 'title' => 'Shop closed Sunday', 'body' => 'Closed all day.', 'websiteVisibility' => 'everyone',
            'startsAt' => '2030-01-17T18:00', 'startsAtShown' => '2030-01-16T18:00:00+00:00', 'endsAt' => '2030-01-24T09:30', 'endsAtShown' => self::ENDS_AT], [], [], InPlace::pressed(ShowAnnouncement::SAVE, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $done = session(AdminFeedback::DONE);
        $parts = InPlace::parts((string) $this->get(self::PAGE.'?'.self::kept(), InPlace::read(ShowAnnouncement::SAVE))->assertOk()->getContent(), ShowAnnouncement::SAVE);

        $this->assertMatchesRegularExpression('#id="announcementChange-startsAt" name="startsAt"\s+value="2030-01-16T18:00"\s+data-testid="announcementStarts"\s*>#', $form, 'A scheduled one\'s start is open.');
        $this->assertStringContainsString('<input type="hidden" name="startsAtShown" value="2030-01-16T18:00:00+00:00">', $form);
        $this->assertStringContainsString('name="websiteVisibility" value="signedIn" checked', $form);
        $this->assertStringNotContainsString('announcementSaveLine', $form, 'Nothing of a scheduled one is shown or sent yet.');
        $call = $this->api->callsTo('PATCH', self::API)[0];
        $this->assertSame(['title' => 'Shop closed Sunday', 'body' => 'Closed all day.', 'websiteVisibility' => 'everyone', 'startsAt' => '2030-01-17T18:00:00Z', 'endsAt' => '2030-01-24T09:30:00Z'], $call['body']);
        $this->assertSame(self::TAG, $call['headers']['If-Match'] ?? null);
        $this->assertStringContainsString('Shop closed Sunday', $parts['announcementHead']);
        $this->assertStringContainsString('value="Shop closed Sunday"', $parts['announcementDetails']);
        $this->assertSame('Announcement saved', $done);
    }

    public function test_save_of_a_current_one_draws_starts_disabled_and_sends_no_start(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->respond('GET', self::API, 200, self::announcement());
        $this->api->respond('PATCH', self::API, 200, self::announcement());

        $form = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->call('PATCH', self::PAGE, ['etag' => self::TAG, 'title' => 'Shop closed Saturday', 'body' => 'Closed.', 'websiteVisibility' => 'signedIn',
            'startsAtShown' => A::MOMENT, 'endsAt' => self::ENDS_TYPED, 'endsAtShown' => self::ENDS_AT], [], [], InPlace::pressed(ShowAnnouncement::SAVE, url(self::PAGE)))->assertNoContent();

        $this->assertMatchesRegularExpression('#name="startsAt"\s+value="'.self::NOW_TYPED.'"[^>]*disabled[^>]*>\s*<div class="form-hint" id="announcementChange-startsAt-hint">It has started\.</div>#', $form);
        $this->assertMatchesRegularExpression('#data-testid="announcementFields">\s*<div class="form-hint mb-3" data-testid="announcementSaveLine">The homes show the change\. What was sent stays sent\.</div>\s*<div#', $form, 'The line stands above the fields.');
        $this->assertSame(['title' => 'Shop closed Saturday', 'body' => 'Closed.', 'websiteVisibility' => 'signedIn', 'endsAt' => self::ENDS_AT], $this->api->callsTo('PATCH', self::API)[0]['body'],
            'An end sent back as it showed keeps its moment, and no start is sent.');
    }

    public function test_a_form_sent_as_it_was_drawn_calls_nothing(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->fallback('GET', self::API, 200, self::announcement(['status' => 'scheduled', 'startsAt' => '2030-01-16T18:00:00Z', 'body' => "Line one.\nLine two."]));
        $fields = self::fieldsOf((string) $this->get(self::PAGE.'?'.self::kept())->assertOk()->getContent());
        $this->api->respond('PATCH', self::API, 200, self::announcement(['title' => 'Shop closed Sunday']));

        $this->patch(self::PAGE.'?'.self::kept(), $fields)->assertRedirect(url(self::PAGE).'?'.self::kept())->assertSessionHas(AdminFeedback::DONE, 'Nothing changed');
        $this->patch(self::PAGE, [...$fields, 'title' => 'Shop closed Sunday'])->assertRedirect(url(self::PAGE).'?'.self::kept());

        $calls = $this->api->callsTo('PATCH', self::API);
        $this->assertCount(1, $calls, 'A form sent as drawn sends nothing; a changed one is sent once.');
        $this->assertSame(['title' => 'Shop closed Sunday', 'body' => "Line one.\r\nLine two.", 'websiteVisibility' => 'signedIn', 'endsAt' => self::ENDS_AT], $calls[0]['body'], 'What the old form sent: the start left out as it showed.');
    }

    public function test_the_save_is_sent_again_after_the_dialog_that_confirms_it_is_you_over_the_page_keeping_where_it_was_opened_from(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->fallback('GET', self::API, 200, self::announcement());
        $this->scriptReauthentication('PATCH', self::API, 200, self::announcement());
        $page = url(self::PAGE).'?'.self::kept();
        $typed = ['etag' => self::TAG, 'title' => 'Open late', 'body' => 'Open until ten.', 'websiteVisibility' => 'signedIn', 'endsAt' => self::ENDS_TYPED, 'endsAtShown' => self::ENDS_AT, ListUrl::FIELD => '/admin/closures/'.A::id('closure')];

        $this->from($page)->patch(self::PAGE.'?'.self::kept(), $typed)->assertRedirect($page);
        $this->get(self::PAGE.'?'.self::kept())->assertOk()->assertSee('data-testid="confirmDialog"', false)->assertSee('data-testid="announcementForm"', false);
        $sendTo = session(Reauthentications::DIALOG_KEY.'.sendTo');
        $this->assertSame('/admin/announcements/'.self::NOTICE, $sendTo, 'The dialog\'s answer goes to the bare address, as a browser sends it.');
        $this->from($page)->patch($sendTo, $this->confirmed())->assertRedirect($page)->assertSessionHas(AdminFeedback::DONE, 'Announcement saved');

        $calls = $this->api->callsTo('PATCH', self::API);
        $this->assertCount(2, $calls);
        $this->assertSame($calls[0]['body'], $calls[1]['body']);
        $this->assertSame([self::TAG, self::TAG], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $calls));
    }

    public function test_a_refusal_of_the_save_an_ended_one_and_one_made_since_by_someone_else_among_them_is_drawn_in_the_form_with_what_was_typed(): void
    {
        $this->signInHolding(self::ALL);
        $page = url(self::PAGE).'?'.self::kept();
        $this->api->respond('PATCH', self::API, 409, A::refusal('announcementEnded', 'This announcement has ended. Post a new one instead.'));
        $this->api->respond('GET', self::API, 200, self::announcement());
        $this->api->respond('PATCH', self::API, 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->respond('GET', self::API, 200, self::announcement(['etag' => '"r0000000000000000000000000000beef"', 'title' => 'Shop closed all weekend']));
        $typed = ['etag' => self::TAG, 'title' => 'Shop closed Sunday', 'body' => 'Closed all day.', 'websiteVisibility' => 'everyone', 'endsAt' => '2030-01-24T09:30', 'endsAtShown' => self::ENDS_AT];

        $this->call('PATCH', self::PAGE.'?'.self::kept(), $typed, [], [], InPlace::pressed(ShowAnnouncement::SAVE, $page))->assertRedirect($page);
        $ended = $this->get(self::PAGE.'?'.self::kept())->assertOk();
        $this->call('PATCH', self::PAGE.'?'.self::kept(), $typed, [], [], InPlace::pressed(ShowAnnouncement::SAVE, $page))->assertRedirect($page);
        $again = $this->get(self::PAGE.'?'.self::kept())->assertOk();

        $ended->assertSeeInOrder(['data-testid="announcementRefused"', 'This announcement has ended. Post a new one instead.'], false);
        $ended->assertSee('value="2030-01-24T09:30"', false)->assertSee('name="websiteVisibility" value="everyone" checked', false);
        $this->assertStringContainsString('data-mh-record-changed', InPlace::part((string) $ended->getContent(), 'announcementHead'));
        $again->assertSeeInOrder(['Shop closed all weekend', 'data-testid="announcementRefused"', 'Someone changed this since you opened it. Open it again and make your change there.'], false);
        $again->assertSee('value="Shop closed Sunday"', false)->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
        $this->assertCount(2, $this->api->callsTo('PATCH', self::API));
    }

    public function test_delete_sends_the_version_tag_and_redraws_the_page_ended_keeping_where_it_was_opened_from_and_a_refusal_is_the_pages_notice(): void
    {
        $this->signInHolding(self::ALL);
        $page = url(self::PAGE).'?'.self::kept();
        $this->api->respond('GET', self::API, 200, self::announcement());
        $this->api->respond('DELETE', self::API, 200, self::announcement(['status' => 'ended', 'retiredAt' => A::MOMENT]));
        $this->api->respond('GET', self::API, 200, self::announcement(['status' => 'ended', 'retiredAt' => A::MOMENT]));
        $this->api->respond('DELETE', self::API, 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->respond('GET', self::API, 200, self::announcement());

        $drawn = InPlace::part((string) $this->get(self::PAGE.'?'.self::kept())->assertOk()->getContent(), 'announcementHead');
        $this->call('DELETE', self::PAGE.'?'.self::kept(), ['etag' => self::TAG], [], [], InPlace::pressed(ShowAnnouncement::WHOLE, $page))->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $parts = InPlace::parts((string) $this->get(self::PAGE.'?'.self::kept(), InPlace::read(ShowAnnouncement::WHOLE))->assertOk()->getContent(), ShowAnnouncement::WHOLE);
        $this->call('DELETE', self::PAGE.'?'.self::kept(), ['etag' => self::TAG], [], [], InPlace::pressed(ShowAnnouncement::WHOLE, $page))->assertRedirect($page);
        $refused = (string) $this->get(self::PAGE.'?'.self::kept(), InPlace::read(ShowAnnouncement::WHOLE))->assertOk()->getContent();

        $this->assertStringContainsString('action="http://localhost'.self::PAGE.'?'.self::kept().'"', $drawn, 'Delete keeps where the page was opened from.');
        $this->assertStringContainsString('data-mh-target="'.ShowAnnouncement::WHOLE.'"', $drawn, 'Delete names the part that holds the form, so the page asks first.');
        $this->assertSame([self::TAG, self::TAG], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $this->api->callsTo('DELETE', self::API)));
        $this->assertStringContainsString('Ended', $parts['announcementHead']);
        $this->assertStringContainsString('data-testid="retiredAt"', $parts['announcementDetails']);
        $this->assertMatchesRegularExpression('#data-mh-notice.*Someone changed this since you opened it\.#s', $refused);
    }

    public function test_the_page_opened_from_the_list_steps_through_it_under_its_status_and_every_press_keeps_the_list(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->fallback('GET', self::API, 200, self::announcement());
        $this->api->respond('GET', self::API.'/neighbors', 200, [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => A::id('newer'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Open house'],
            'next' => ['id' => A::id('older'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Old news'],
            'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ]);
        $kept = ListUrl::FIELD.'='.rawurlencode('/admin/announcements?status=current');

        $html = (string) $this->get(self::PAGE.'?'.$kept)->assertOk()->getContent();

        $head = InPlace::part($html, 'announcementHead');
        $this->assertStringContainsString('href="/admin/announcements?status=current" title="Back to the list" data-testid="back"', $head);
        $this->assertStringContainsString('href="'.url('/admin/announcements/'.A::id('newer')).'?'.$kept.'" rel="prev"', $head);
        $this->assertStringContainsString('href="'.url('/admin/announcements/'.A::id('older')).'?'.$kept.'" rel="next"', $head);
        $this->assertStringContainsString('2 of 3', $head);
        $this->assertSame(['status' => 'current'], $this->api->callsTo('GET', self::API.'/neighbors')[0]['query'], 'The read is asked with the list\'s status.');
        $this->assertStringContainsString('action="http://localhost'.self::PAGE.'?'.$kept.'"', InPlace::part($html, 'announcementDetails'), 'Save keeps the list.');
        $this->assertStringContainsString('<input type="hidden" name="'.ListUrl::FIELD.'" value="/admin/announcements?status=current">', $html, 'and carries it across the dialog.');
        $this->assertStringContainsString('href="http://localhost'.self::PAGE.'?'.$kept.'"', $head, 'Discard keeps the list.');
    }

    public function test_the_dialog_cancelled_draws_the_new_page_with_what_was_typed_and_the_same_key_and_posts_nothing_more(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->fallback('GET', '/api/v1/messageTransports', 200, A::list([]));
        $this->scriptReauthentication('POST', '/api/v1/announcements', 201, self::announcement());

        $this->from(url('/admin/announcements/review'))->post('/admin/announcements/new', self::typed())->assertRedirect(url('/admin/announcements/new'));
        $state = session(Reauthentications::DIALOG_KEY.'.state');
        $this->assertIsString($state, 'The dialog was drawn.');
        $this->get('/confirm/cancel?state='.urlencode($state))->assertRedirect(url('/admin/announcements/new'));
        $html = (string) $this->get('/admin/announcements/new')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="confirmDialog"', $html);
        $this->assertStringContainsString('value="Shop closed Saturday"', $html, 'What was typed comes back.');
        $this->assertStringContainsString('name="idempotencyKey" value="'.self::KEY.'"', $html, 'With the same key, so a second Post posts once.');
        $this->assertStringContainsString('data-mh-record-changed', InPlace::part($html, 'announcementNewHead'));
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/announcements'), 'Nothing is sent again.');
    }

    public function test_a_review_posted_by_a_person_who_may_not_post_goes_back_to_the_new_page_with_the_kits_words_and_draws_no_review(): void
    {
        $this->signInHolding(['messages.broadcast.view']);
        $this->api->fallback('GET', '/api/v1/messageTransports', 200, A::list([]));

        $this->post('/admin/announcements/review', self::typed())->assertRedirect(url('/admin/announcements/new'));
        $html = (string) $this->get('/admin/announcements/new')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="announcementRefused".*'.preg_quote(NoPermission::WORDS, '#').'#s', $html);
        $this->assertStringNotContainsString('Post this announcement?', $html);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/announcements'));
    }

    /**
     * The destination the page was opened from, a closure's page, as an address's query carries it.
     */
    private static function kept(): string
    {
        return ListUrl::FIELD.'='.rawurlencode('/admin/closures/'.A::id('closure'));
    }

    /**
     * Script an action refused once for a reauthentication and then done, with the reauthentication begun and
     * answered.
     *
     * @param  string  $method  The action's method at the API.
     * @param  string  $path  The action's path at the API.
     * @param  int  $status  Its success's status.
     * @param  array<string, mixed>  $success  Its success's body.
     */
    private function scriptReauthentication(string $method, string $path, int $status, array $success): void
    {
        $this->api->respond($method, $path, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond($method, $path, $status, $success);
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);
    }

    /**
     * The dialog's answer, as its form sends it.
     *
     * @return array<string, string>
     */
    private function confirmed(): array
    {
        $state = session(Reauthentications::DIALOG_KEY.'.state');
        $this->assertIsString($state, 'The dialog was drawn.');

        return [Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'];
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
        $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('form[data-testid="announcementForm"]');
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
     * The form of a new announcement as it is sent: Starts as it was drawn, an end a week on, Everyone,
     * both channels, one destination and the same destination as a pinned destination ticked.
     *
     * @return array<string, mixed>
     */
    private static function typed(): array
    {
        $general = (new AnnouncementDestination(A::id('chat'), 'C0001', '#general', 'Sample chat'))->value();

        return [
            'title' => 'Shop closed Saturday', 'body' => "The shop is closed for a *clean-up*.\n- Bring gloves", 'idempotencyKey' => self::KEY,
            'startsAt' => self::NOW_TYPED, 'startsAtShown' => self::NOW_TYPED, 'endsAt' => self::ENDS_TYPED, 'websiteVisibility' => 'everyone',
            'channels' => ['email' => '1', 'text' => '1'], 'destinations' => [$general], 'pinnedDestinations' => [$general],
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
            'startsAt' => A::MOMENT, 'endsAt' => self::ENDS_AT, 'websiteVisibility' => 'signedIn', 'postedAt' => A::MOMENT, 'postedBy' => A::personSummary('poster', 'Sample Poster'), 'postedByIntegrationKey' => null,
            'broadcastId' => null, 'retiredAt' => null, 'pinnedDestinations' => [],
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
     * A destination as listDestinations answers it.
     *
     * @param  string  $destination  Its id.
     * @param  string  $name  Its name.
     * @param  ?int  $pinMaxLength  The most characters it holds as a pinned destination; null where it is not one.
     * @return array<string, mixed>
     */
    private static function destination(string $destination, string $name, ?int $pinMaxLength = null): array
    {
        return ['etag' => '"r3b2a1908f7e6d5c4b3a29180f7e6d5c4"', 'destination' => $destination, 'name' => $name, 'private' => false, 'pinMaxLength' => $pinMaxLength];
    }

    /**
     * A pinned destination as readAnnouncement answers it.
     *
     * @param  string  $destination  Its id.
     * @param  string  $name  Its name.
     * @param  string  $state  Where the announcement stands there.
     * @param  ?string  $waitingFor  What a waiting one waits for.
     * @param  ?string  $failureReason  Why a failed one failed.
     * @param  bool  $changedInBetween  Whether someone changed the destination.
     * @return array<string, mixed>
     */
    private static function persistent(string $destination, string $name, string $state, ?string $waitingFor = null, ?string $failureReason = null, bool $changedInBetween = false): array
    {
        return ['pluginId' => A::id('chat'), 'destination' => $destination, 'name' => $name, 'state' => $state, 'waitingFor' => $waitingFor, 'failureReason' => $failureReason, 'changedInBetween' => $changedInBetween];
    }

    /**
     * The broadcast that sent an announcement, as readBroadcast answers it: sending by email, its two shared
     * destinations one sent and one waiting.
     *
     * @return array<string, mixed>
     */
    private static function broadcast(): array
    {
        return [
            'id' => A::id('broadcast'), 'etag' => '"r943c7bdb5fd4a29432336e66989c2918"', 'name' => 'Shop closed Saturday', 'status' => 'sending', 'channels' => ['email', 'chatChannel'],
            'longVersion' => ['subject' => 'Shop closed Saturday', 'body' => 'The shop is closed for a *clean-up*.'], 'shortVersion' => ['body' => "Shop closed Saturday\n\nThe shop is closed."],
            'lists' => [['id' => A::id('everyone'), 'etag' => '"r470e8e2fa7f2d88e2b7dfebafcb2011d"', 'name' => 'Members in good standing']],
            'destinations' => [['pluginId' => A::id('chat'), 'destination' => 'C0001', 'name' => '#general', 'state' => 'sent'], ['pluginId' => A::id('chat'), 'destination' => 'C0002', 'name' => null, 'state' => 'waiting']],
            'sendAt' => A::MOMENT, 'sendOrderedBy' => A::personSummary('poster', 'Sample Poster'), 'startedAt' => A::MOMENT, 'finishedAt' => null, 'canceledAt' => null,
            'results' => [['channel' => 'email', 'recipients' => 412, 'waiting' => 109, 'sent' => 300, 'delivered' => 290, 'bounced' => 4, 'complained' => 1, 'failed' => 3, 'unsubscribed' => 2]],
            'createdAt' => A::MOMENT, 'recipientCounts' => null, 'announcementId' => null,
        ];
    }
}
