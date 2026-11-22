<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Announcements;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Announcements\AnnouncementPlace;
use App\Http\Controllers\Admin\Announcements\ShowAnnouncement;
use App\Http\Middleware\AnswerModal;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The announcement screens (docs/design.md MSG-12), with the client faked, so nothing is posted or sent
 * anywhere: the menu entry and who is offered it; the list with its status filter; the form's ticks from
 * the transports and their places, a transport whose places cannot be read, and transports that cannot be
 * read; the confirm, which names each tick and calls nothing; the post, sent with the form's one key, the
 * same on a second press, again after the dialog that confirms it is you, and refused in place; the
 * announcement's page with where it went; Edit with its version tag and a stale save; Retire; and each
 * control drawn disabled for a person who may not post announcements.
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

    /** The end a post sends: the end of the day thirty days after the day the tests of a post stop the clock on, in UTC. */
    private const string ENDS_AT = '2030-02-15T00:00:00Z';

    private const array ALL = ['messages.blast.view', 'messages.blast.write', 'messages.blast.send'];

    public function test_the_menu_offers_announcements_after_blasts_to_a_person_who_may_read_blasts(): void
    {
        $this->signInHolding(['messages.blast.view', 'messages.channel.view']);
        $this->api->answer('GET', '/api/v1/announcements', 200, A::list([]));

        $offered = $this->get('/admin/announcements')->assertOk();

        self::assertMenuOffers($offered, 'Announcements');
        $offered->assertSeeInOrder(['<span class="nav-link-title">Blasts</span>', '<span class="nav-link-title">Announcements</span>', '<span class="nav-link-title">Channels</span>'], false);
        self::assertMenuEntryIn($offered, 'Announcements', 'Communications');
    }

    public function test_the_menu_draws_announcements_disabled_for_a_person_who_may_not_read_blasts(): void
    {
        $this->signInHolding(['messages.list.view']);
        $this->api->answer('GET', '/api/v1/announcements', 200, A::list([]));

        self::assertMenuDisables($this->get('/admin/announcements')->assertOk(), 'Announcements');
    }

    public function test_the_list_names_each_announcement_with_when_by_whom_where_and_its_status_and_is_filtered_by_status(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', '/api/v1/announcements', 200, A::list([
            self::announcement(['id' => A::id('sent'), 'title' => 'Shop closed Saturday', 'websiteVisibility' => 'everyone', 'blastId' => A::id('blast')]),
            self::announcement(['id' => A::id('keyed'), 'title' => 'Laser back', 'postedBy' => null, 'postedByIntegrationKeyId' => A::id('key')]),
            self::announcement(['id' => A::id('old'), 'title' => 'Old news', 'status' => 'ended', 'retiredAt' => A::MOMENT]),
        ], 'nextAnnouncements'));
        $this->api->answer('GET', '/api/v1/announcements', 200, A::list([]));

        $page = $this->get('/admin/announcements')->assertOk();
        $filtered = $this->get('/admin/announcements?status=ended')->assertOk();

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Title', 'Posted', 'By', 'Where', 'Status']);
        $page->assertSeeInOrder(['Shop closed Saturday', '15 Jan 2030', 'Sample Poster', 'Homepage, Website', 'Blast', 'Current', 'Laser back', 'An integration key', 'Homepage', 'Current', 'Old news', 'Ended']);
        $page->assertSee('href="http://localhost/admin/announcements/'.A::id('sent').'"', false);
        $page->assertSee('href="http://localhost/admin/blasts/'.A::id('blast').'"', false);
        $page->assertSee('cursor=nextAnnouncements', false);
        $page->assertSee('data-testid="newAnnouncement">New announcement</a>', false);
        $filtered->assertSee('No announcements');
        $this->assertSame(['status' => 'ended', 'limit' => '50'], $this->api->callsTo('GET', '/api/v1/announcements')[1]['query']);
    }

    public function test_new_announcement_is_drawn_disabled_for_a_person_who_may_not_post_them(): void
    {
        $this->signInHolding(['messages.blast.view']);
        $this->api->answer('GET', '/api/v1/announcements', 200, A::list([]));

        self::assertControlDisabled($this->get('/admin/announcements')->assertOk(), 'newAnnouncement');
    }

    public function test_the_form_ticks_the_homepage_for_good_and_offers_the_website_each_channel_and_each_place_the_transports_list(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', '/api/v1/messageTransports', 200, A::list([
            self::transport('mail', 'Sample mail', ['email', 'text']),
            self::transport('chat', 'Sample chat', ['chatChannel']),
            self::transport('down', 'Sample chat two', ['chatChannel']),
        ]));
        $this->api->answer('GET', '/api/v1/messageTransports/'.A::id('chat').'/sharedPlaces', 200, A::list([self::place('C0001', '#general'), self::place('C0002', '#shop-news')]));
        $this->api->answer('GET', '/api/v1/messageTransports/'.A::id('down').'/sharedPlaces', 503, A::refusal('unavailable', 'The chat service did not answer. Try again in a minute.'));

        $page = $this->get('/admin/announcements/new')->assertOk();
        $html = (string) $page->getContent();

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['New announcement', 'Title', 'Body', '*text*', 'Send to', 'Homepage', 'Always shown', 'Website',
            'Sample mail', 'Email: members in good standing', 'Text: members who agreed to texts',
            'Sample chat', '#general', '#shop-news', 'Sample chat two', 'The chat service did not answer. Try again in a minute.'], false);
        $page->assertDontSee('file:id', false);
        $this->assertMatchesRegularExpression('#type="checkbox" checked disabled[^>]*data-testid="tickHomepage"#', $html);
        $this->assertStringContainsString('name="where[website]" value="1"', $html);
        $this->assertStringContainsString('name="channels[email]" value="1"', $html);
        $this->assertStringContainsString('name="places[]" value="'.e((new AnnouncementPlace(A::id('chat'), 'C0002', '#shop-news', 'Sample chat'))->value()).'"', $html);
        $this->assertSame(1, preg_match_all('/name="idempotencyKey" value="[0-9a-f]{32}"/', $html), 'The form carries one key.');
        $this->assertStringContainsString('action="http://localhost/admin/announcements/review"', $html);
    }

    public function test_where_the_transports_cannot_be_read_the_form_says_so_and_still_offers_the_homepage_and_the_website(): void
    {
        $this->signInHolding(['messages.blast.view', 'messages.blast.send']);
        $this->api->answer('GET', '/api/v1/messageTransports', 403, A::refusal('permissionMissing', 'You can\'t see the message transports.', permission: 'messages.blast.write'));

        $page = $this->get('/admin/announcements/new')->assertOk();

        $page->assertSeeInOrder(['Homepage', 'Website', 'You can&#039;t see the message transports.'], false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/messageTransports/'.A::id('chat').'/sharedPlaces'));
    }

    public function test_the_confirm_names_each_tick_in_plain_words_carries_the_form_and_its_key_and_calls_nothing(): void
    {
        $this->signInHolding(self::ALL);
        $calls = count($this->api->calls);

        $page = $this->post('/admin/announcements/review', self::typed())->assertOk();

        $page->assertSeeInOrder(['Post this announcement?', 'Shop closed Saturday',
            'It is shown on the homepage to everyone who signs in.', 'It is shown on the website to every visitor.',
            'It is sent by email to every member in good standing.', 'It is sent by text to every member who agreed to texts.',
            'It is posted to #general on Sample chat.', 'What is sent can&#039;t be taken back.'], false);
        $page->assertSee('<input type="hidden" name="idempotencyKey" value="'.self::KEY.'">', false);
        $page->assertSee('action="http://localhost/admin/announcements"', false);
        $page->assertSee('<input type="hidden" name="channels[text]" value="1">', false);
        $this->assertSame([], array_filter(array_slice($this->api->calls, $calls), static fn (array $call): bool => str_contains($call['path'], 'announcements') || str_contains($call['path'], 'messageTransports')), 'The confirm asks nothing of the API.');
    }

    public function test_a_post_sends_every_tick_once_with_the_forms_key_and_a_second_press_repeats_the_same_key(): void
    {
        $this->signInHolding(self::ALL);
        $this->travelTo(new \DateTimeImmutable(A::MOMENT));
        $list = url('/admin/announcements');
        $this->api->answer('POST', '/api/v1/announcements', 201, self::announcement(['websiteVisibility' => 'everyone', 'blastId' => A::id('blast')]));
        $this->api->answer('POST', '/api/v1/announcements', 201, self::announcement(['websiteVisibility' => 'everyone', 'blastId' => A::id('blast')]));

        $this->call('POST', '/admin/announcements', self::typed(), [], [], InPlace::fromModal($list))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url(self::PAGE));
        // A second press hours later on the same day sends the same end, so its body is the first's.
        $this->travelTo(new \DateTimeImmutable('2030-01-15T21:10:07Z'));
        $this->call('POST', '/admin/announcements', self::typed(), [], [], InPlace::fromModal($list))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url(self::PAGE));

        $calls = $this->api->callsTo('POST', '/api/v1/announcements');
        $this->assertSame([
            'title' => 'Shop closed Saturday', 'body' => "The shop is closed for a *clean-up*.\n- Bring gloves",
            'endsAt' => self::ENDS_AT, 'websiteVisibility' => 'everyone', 'channels' => ['email', 'text'],
            'sharedPlaces' => [['pluginId' => A::id('chat'), 'place' => 'C0001']],
        ], $calls[0]['body']);
        $this->assertSame(self::KEY, $calls[0]['headers']['Idempotency-Key'] ?? null);
        $this->assertSame(self::KEY, $calls[1]['headers']['Idempotency-Key'] ?? null, 'A second press sends the same key, so the server sends nothing again.');
        $this->assertSame($calls[0]['body'], $calls[1]['body']);
        $this->assertSame('Posted.', session('admin.done'));
    }

    public function test_a_post_with_the_homepage_alone_sends_no_channel_and_no_place(): void
    {
        $this->signInHolding(self::ALL);
        $this->travelTo(new \DateTimeImmutable(A::MOMENT));
        $this->api->answer('POST', '/api/v1/announcements', 201, self::announcement());

        $this->post('/admin/announcements', ['title' => 'Open late', 'body' => 'Open until ten.', 'idempotencyKey' => self::KEY])->assertRedirect(url(self::PAGE));

        $this->assertSame(['title' => 'Open late', 'body' => 'Open until ten.', 'endsAt' => self::ENDS_AT, 'websiteVisibility' => 'signedIn'], $this->api->callsTo('POST', '/api/v1/announcements')[0]['body']);
    }

    public function test_the_end_a_post_sends_is_the_end_of_the_day_thirty_days_on_where_the_organization_is(): void
    {
        $this->signInHolding(self::ALL, 'America/New_York');
        // Half past four in the morning in New York, on the fifteenth of January.
        $this->travelTo(new \DateTimeImmutable(A::MOMENT));
        $this->api->answer('POST', '/api/v1/announcements', 201, self::announcement());

        $this->post('/admin/announcements', ['title' => 'Open late', 'body' => 'Open until ten.', 'idempotencyKey' => self::KEY])->assertRedirect(url(self::PAGE));

        $this->assertSame('2030-02-15T05:00:00Z', $this->api->callsTo('POST', '/api/v1/announcements')[0]['body']['endsAt'] ?? null, 'Midnight at the end of the fourteenth of February, New York time.');
    }

    public function test_back_from_the_confirm_posts_nothing_and_draws_the_form_with_what_was_typed_and_the_same_key(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', '/api/v1/messageTransports', 200, A::list([self::transport('mail', 'Sample mail', ['email', 'text']), self::transport('chat', 'Sample chat', ['chatChannel'])]));
        $this->api->answer('GET', '/api/v1/messageTransports/'.A::id('chat').'/sharedPlaces', 200, A::list([self::place('C0001', '#general'), self::place('C0002', '#shop-news')]));

        $form = (string) $this->post('/admin/announcements', [...self::typed(), 'press' => 'back'])->assertOk()->getContent();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/announcements'));
        $this->assertStringContainsString('name="idempotencyKey" value="'.self::KEY.'"', $form);
        $this->assertStringContainsString('value="Shop closed Saturday"', $form);
        $this->assertStringContainsString('name="where[website]" value="1" checked', $form);
        $this->assertStringContainsString('name="channels[text]" value="1" checked', $form);
        $this->assertMatchesRegularExpression('#C0001[^>]*" checked data-testid="tickPlace"#', $form);
        $this->assertDoesNotMatchRegularExpression('#C0002[^>]*" checked#', $form);
    }

    public function test_the_post_is_sent_again_after_the_dialog_that_confirms_it_is_you_once_with_the_same_key(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', '/api/v1/announcements', 200, A::list([]));

        $again = $this->sendThroughReauthentication('POST', '/api/v1/announcements', 201, self::announcement(), url('/admin/announcements'), 'POST', '/admin/announcements',
            ['title' => 'Open late', 'body' => 'Open until ten.', 'idempotencyKey' => self::KEY, 'channels' => ['email' => '1']], 'postAnnouncement', []);

        $again->assertRedirect(url(self::PAGE));
        $calls = $this->api->callsTo('POST', '/api/v1/announcements');
        $this->assertSame([self::KEY, self::KEY], array_map(static fn (array $call): ?string => $call['headers']['Idempotency-Key'] ?? null, $calls));
    }

    public function test_each_refusal_of_the_post_goes_back_to_the_form_in_the_servers_words_with_what_was_typed_and_ticked(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->fallback('GET', '/api/v1/messageTransports', 200, A::list([self::transport('mail', 'Sample mail', ['email', 'text']), self::transport('chat', 'Sample chat', ['chatChannel'])]));
        $this->api->fallback('GET', '/api/v1/messageTransports/'.A::id('chat').'/sharedPlaces', 200, A::list([self::place('C0001', '#general')]));
        $refusals = [
            [422, A::refusal('unknownReference', 'Sample chat does not list that place now.', ['sharedPlaces.0.place' => 'Choose a place the chat service lists.'])],
            [422, A::refusal('settingsNeeded', 'An email to every member needs settings that are not set yet. Set them first.')],
            [400, A::refusal('malformed', 'The announcement cannot be posted as it is.', ['body' => 'A text carries at most 1,600 characters.'])],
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
            $this->assertStringContainsString('name="where[website]" value="1" checked', $drawn[$index]);
            $this->assertMatchesRegularExpression('#C0001[^>]*" checked data-testid="tickPlace"#', $drawn[$index]);
        }
        $this->assertStringContainsString('A text carries at most 1,600 characters.', $drawn[2]);
        $this->assertMatchesRegularExpression('#class="form-control is-invalid" id="announcement-body"#', $drawn[2]);
        $this->assertCount(3, $this->api->callsTo('POST', '/api/v1/announcements'), 'Each press is sent once, and nothing more.');
    }

    public function test_the_page_shows_the_text_drawn_with_its_marks_and_where_it_went_with_each_places_name_or_id_and_state_read_again_while_sending(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', self::API, 200, self::announcement(['websiteVisibility' => 'everyone', 'blastId' => A::id('blast'),
            'body' => "# Clean-up\nThe shop is closed for a *clean-up*.\n<script>alert(1)</script> [Details](https://example.org/news) [Bad](javascript:alert(1))"]));
        $this->api->answer('GET', '/api/v1/blasts/'.A::id('blast'), 200, self::blast());

        $page = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $text = InPlace::part($page, 'announcementText');
        $this->assertStringContainsString('<h3 class="mt-3">Clean-up</h3>', $text);
        $this->assertStringContainsString('<em>clean-up</em>', $text);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $text);
        $this->assertStringContainsString('<a href="https://example.org/news" rel="noopener noreferrer">Details</a>', $text);
        $this->assertStringNotContainsString('href="javascript', $text);
        $where = InPlace::part($page, 'announcementWhere');
        $this->assertStringContainsString('data-mh-read-again="'.ShowAnnouncement::READ_AGAIN_SECONDS.'"', $where);
        $this->assertMatchesRegularExpression('#Homepage.*Always shown.*Website.*Shown.*Email.*300 of 412 sent, 3 failed.*\#general.*Sent.*C0002.*Waiting.*Sending#s', $where);
        $this->assertStringNotContainsString('C0001', $where, 'A place with a name shows its name, not its id.');
        $this->assertStringContainsString('href="http://localhost/admin/blasts/'.A::id('blast').'"', $where);
        $this->assertStringContainsString('Retire Shop closed Saturday?', InPlace::part($page, 'announcementActions'));
        $this->assertStringContainsString('What was sent stays sent.', InPlace::part($page, 'announcementActions'));
    }

    public function test_where_nothing_was_sent_the_page_reads_no_blast_and_is_not_read_again(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', self::API, 200, self::announcement());

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSee('Not shown')->assertDontSee('data-mh-read-again', false)->assertDontSee('Open the blast');
        $this->assertSame([], array_filter($this->api->calls, static fn (array $call): bool => str_starts_with($call['path'], '/api/v1/blasts')));
    }

    public function test_edit_and_retire_are_drawn_disabled_for_a_person_who_may_not_post_and_an_ended_one_offers_neither(): void
    {
        $this->signInHolding(['messages.blast.view']);
        $this->api->answer('GET', self::API, 200, self::announcement());
        $this->api->answer('GET', self::API, 200, self::announcement(['status' => 'ended', 'retiredAt' => A::MOMENT]));

        $actions = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'announcementActions');
        $retired = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'announcementActions');

        InPlace::assertDisabledIn($actions, 'editAnnouncement');
        InPlace::assertDisabledIn($actions, 'retireAnnouncement');
        $this->assertStringContainsString('Ended', $retired);
        $this->assertStringNotContainsString('editAnnouncement', $retired);
        $this->assertControlsDisabledNotLeftOut(self::PAGE, [PermissionKey::MessagesBlastView], function (): void {
            $this->api->answer('GET', self::API, 200, self::announcement());
        });
    }

    public function test_edit_sends_the_title_and_body_with_the_version_tag_and_redraws_the_page_in_place(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', self::API, 200, self::announcement());
        $this->api->answer('PATCH', self::API, 200, self::announcement(['title' => 'Shop closed Sunday']));
        $this->api->answer('GET', self::API, 200, self::announcement(['title' => 'Shop closed Sunday']));

        $form = $this->get(self::PAGE.'/edit')->assertOk();
        $this->call('PATCH', self::PAGE, ['etag' => self::TAG, 'title' => 'Shop closed Sunday', 'body' => 'Closed all day.'], [], [], InPlace::fromModal(url(self::PAGE)))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url(self::PAGE));
        $done = session('admin.done');
        $parts = InPlace::parts((string) $this->get(self::PAGE, InPlace::read(ShowAnnouncement::CHANGE))->assertOk()->getContent(), ShowAnnouncement::CHANGE);

        $form->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false)->assertSee('value="Shop closed Saturday"', false)->assertDontSee('Website');
        $call = $this->api->callsTo('PATCH', self::API)[0];
        $this->assertSame(['title' => 'Shop closed Sunday', 'body' => 'Closed all day.'], $call['body']);
        $this->assertSame(self::TAG, $call['headers']['If-Match'] ?? null);
        $this->assertStringContainsString('Shop closed Sunday', $parts['announcementHead']);
        $this->assertSame('Saved.', $done);
    }

    public function test_a_save_made_since_by_someone_else_is_drawn_in_the_form_in_the_servers_words_with_what_was_typed(): void
    {
        $this->signInHolding(self::ALL);
        $form = url(self::PAGE.'/edit');
        $this->api->answer('PATCH', self::API, 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->answer('GET', self::API, 200, self::announcement(['etag' => '"r0000000000000000000000000000beef"', 'title' => 'Shop closed all weekend']));

        $this->call('PATCH', self::PAGE, ['etag' => self::TAG, 'title' => 'Shop closed Sunday', 'body' => 'Closed all day.'], [], [], InPlace::fromModal(url(self::PAGE)))->assertRedirect($form);
        $again = $this->get($form)->assertOk();

        $again->assertSeeInOrder(['Edit Shop closed all weekend', 'data-testid="refusal"', 'Someone changed this since you opened it. Open it again and make your change there.'], false);
        $again->assertSee('value="Shop closed Sunday"', false)->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
        $this->assertCount(1, $this->api->callsTo('PATCH', self::API));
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
     * The form of a new announcement as it is sent: the website, both channels and one shared place ticked.
     *
     * @return array<string, mixed>
     */
    private static function typed(): array
    {
        return [
            'title' => 'Shop closed Saturday', 'body' => "The shop is closed for a *clean-up*.\n- Bring gloves", 'idempotencyKey' => self::KEY,
            'where' => ['website' => '1'], 'channels' => ['email' => '1', 'text' => '1'],
            'places' => [(new AnnouncementPlace(A::id('chat'), 'C0001', '#general', 'Sample chat'))->value()],
        ];
    }

    /**
     * An announcement as its reads answer it, for a reader of blasts: current, posted by a person, shown on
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
            'blastId' => null, 'retiredAt' => null,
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
     * @return array<string, mixed>
     */
    private static function place(string $place, string $name): array
    {
        return ['etag' => '"r3b2a1908f7e6d5c4b3a29180f7e6d5c4"', 'place' => $place, 'name' => $name, 'persistentMost' => null];
    }

    /**
     * The blast that sent an announcement, as readBlast answers it: sending by email, its two shared
     * places one sent and one waiting.
     *
     * @return array<string, mixed>
     */
    private static function blast(): array
    {
        return [
            'id' => A::id('blast'), 'etag' => '"r943c7bdb5fd4a29432336e66989c2918"', 'name' => 'Shop closed Saturday', 'status' => 'sending', 'channels' => ['email', 'chatChannel'],
            'longVersion' => ['subject' => 'Shop closed Saturday', 'body' => 'The shop is closed for a *clean-up*.'], 'shortVersion' => ['body' => "Shop closed Saturday\n\nThe shop is closed."],
            'lists' => [['id' => A::id('everyone'), 'etag' => '"r470e8e2fa7f2d88e2b7dfebafcb2011d"', 'name' => 'Members in good standing']],
            'sharedPlaces' => [['pluginId' => A::id('chat'), 'place' => 'C0001', 'name' => '#general', 'state' => 'sent'], ['pluginId' => A::id('chat'), 'place' => 'C0002', 'name' => null, 'state' => 'waiting']],
            'sendAt' => A::MOMENT, 'sendOrderedBy' => A::personSummary('poster', 'Sample Poster'), 'startedAt' => A::MOMENT, 'finishedAt' => null, 'canceledAt' => null,
            'results' => [['channel' => 'email', 'recipients' => 412, 'waiting' => 109, 'sent' => 300, 'delivered' => 290, 'bounced' => 4, 'complained' => 1, 'failed' => 3, 'unsubscribed' => 2]],
            'createdAt' => A::MOMENT, 'recipientCounts' => null, 'announcementId' => null,
        ];
    }
}
