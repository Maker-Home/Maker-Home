<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Closures;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Announcements\AnnouncementDestination;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Admin\Closures\ClosureWords;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\ListUrl;
use App\Support\Kit\NoPermission;
use App\Support\SignIn\TokenGrant;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\Sessions\SessionsScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The admin's pages of closures (docs/design.md EVT-27): the menu's entry, the list, the three pages that
 * declare a closure, each carrying what the one before took as hidden fields, the announcement's card
 * filled from the period and the reason, the call as sent, the reauthentication it leads to, each refusal
 * on the page whose field it names, Declare and Lift for a person with both permissions, the closure's
 * alone or neither, a closure's page in each state with its announcements under the record head, stepping
 * through the list, and lifting through the act's page and its review. Every answer is scripted, from the test's clock, in a zone that is not UTC, so nothing is
 * declared, posted or sent anywhere.
 */
final class ClosureScreensTest extends SessionsScreenTestCase
{
    /** The closures at the API. */
    private const string CLOSURES = '/api/v1/closures';

    /** The sessions an admin lists over a span. */
    private const string EVENTS = '/api/v1/sessions';

    /** An idempotency key as the check draws one. */
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /** The three sessions of the period. */
    private const string FIRST = 'EventEventEventEvent0A';

    private const string SECOND = 'EventEventEventEvent0B';

    private const string THIRD = 'EventEventEventEvent0C';

    /** The transports at the API. */
    private const string TRANSPORTS = '/api/v1/messageTransports';

    /** What a person who lifts closures holds: the closures' permissions and posting announcements. */
    private const array LIFTER = [PermissionKey::EventsClosureView, PermissionKey::EventsClosureCreate, PermissionKey::EventsClosureLift, PermissionKey::MessagesBroadcastSend, PermissionKey::MessagesAnnouncementCreate, PermissionKey::MessagesAnnouncementDelete, PermissionKey::MessagesAnnouncementEdit, PermissionKey::MessagesBroadcastCancelSend];

    /** The closure's version tag, as its read answers it. */
    private const string TAG = '"r132af3a3f1d91ca1a45f98e19b755c16"';

    /**
     * A closure as the API answers it, a field given as null left out, as the server leaves it.
     *
     * @param  string  $state  Its state.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function closure(string $state = 'declared', array $fields = []): array
    {
        $closure = [
            'id' => A::id('closure'),
            'etag' => self::TAG,
            'startsAt' => self::at('+1 day'),
            'endsAt' => self::at('+5 days'),
            'reason' => 'A storm is coming.',
            'announcementId' => A::id('announcement'),
            'state' => $state,
            'declaredBy' => A::personSummary('board', 'Sample Board Member'),
            'createdAt' => self::at('-1 hour'),
            ...$fields,
        ];

        return array_filter($closure, static fn (mixed $value): bool => $value !== null);
    }

    /**
     * A published session, as listSessions answers it.
     *
     * @param  string  $id  Its id.
     * @param  string  $title  Its title.
     * @param  string  $starts  When it starts, from now.
     * @param  int  $registered  How many are registered.
     * @param  bool  $instructor  Whether it has an instructor on record.
     * @param  string  $state  Its state.
     * @return array<string, mixed>
     */
    private static function sessionAnswer(string $id, string $title, string $starts, int $registered, bool $instructor, string $state = 'published'): array
    {
        $at = self::at($starts);

        return self::managed(['state' => $state, 'publishedAt' => self::at('-2 days')], [
            'id' => $id,
            'etag' => '"r3f036c5e7876fdef69a08dce367ea00e"',
            'title' => $title,
            'startsAt' => $at, 'endsAt' => self::at($starts.' +2 hours'), 'startsOn' => substr($at, 0, 10),
            'registeredCount' => $registered,
            'instructors' => $instructor ? [['id' => A::id('teacher'), 'etag' => '"rbd126cc1e2af6d855089a60494b2783d"', 'name' => 'Sample Instructor', 'photoUrl' => null]] : [],
        ]);
    }

    /**
     * The period's sessions, the list answers them every time: one outside the period, one draft, and
     * three published, out of order.
     */
    private function scriptPeriodEvents(): void
    {
        $this->api->fallback('GET', self::EVENTS, 200, A::list([
            self::sessionAnswer(self::THIRD, 'Sample session three', '+4 days', 4, false),
            self::sessionAnswer(self::FIRST, 'Sample session one', '+2 days', 3, true),
            self::sessionAnswer('EventEventEventEvent0D', 'Sample session outside', '+9 days', 1, true),
            self::sessionAnswer('EventEventEventEvent0E', 'Sample draft', '+3 days', 0, true, 'draft'),
            self::sessionAnswer(self::SECOND, 'Sample session two', '+3 days', 5, true),
        ]));
    }

    /**
     * The fields the period's page sends.
     *
     * @return array<string, string>
     */
    private static function period(): array
    {
        return ['startsAt' => self::typed(self::at('+1 day')), 'endsAt' => self::typed(self::at('+5 days')), 'reason' => 'A storm is coming.'];
    }

    /**
     * The announcement's fields as the sessions' page sends them: typed, everyone on the website, email and
     * one destination ticked.
     *
     * @return array<string, mixed>
     */
    private static function announced(): array
    {
        return ['title' => 'Closed for the storm', 'body' => "The space is closed.\nStay safe.", 'websiteVisibility' => 'everyone',
            'channels' => ['email' => '1'], 'destinations' => [self::general()->value()]];
    }

    /**
     * The destination the transports list, as a tick names it.
     */
    private static function general(): AnnouncementDestination
    {
        return new AnnouncementDestination(A::id('chat'), 'C0001', '#general', 'Sample chat');
    }

    /**
     * The closure's page.
     */
    private static function page(): string
    {
        return 'http://localhost/admin/closures/'.A::id('closure');
    }

    /**
     * The lift's call at the API.
     */
    private static function liftPath(): string
    {
        return self::CLOSURES.'/'.A::id('closure').'/lift';
    }

    /**
     * The transports, every time they are read: one that carries email and text, and one that posts to a
     * destination it also lists as persistent.
     */
    private function scriptTransports(): void
    {
        $this->api->fallback('GET', self::TRANSPORTS, 200, A::list([
            ['etag' => '"r7c1e0d9b8a7f6e5d4c3b2a1908f7e6d5"', 'pluginId' => A::id('mail'), 'name' => 'Sample mail', 'channels' => ['email', 'text']],
            ['etag' => '"r7c1e0d9b8a7f6e5d4c3b2a1908f7e6d5"', 'pluginId' => A::id('chat'), 'name' => 'Sample chat', 'channels' => ['chatChannel']],
        ]));
        $this->api->fallback('GET', self::TRANSPORTS.'/'.A::id('chat').'/destinations', 200, A::list([
            ['etag' => '"r3b2a1908f7e6d5c4b3a29180f7e6d5c4"', 'destination' => 'C0001', 'name' => '#general', 'pinMaxLength' => 250],
        ]));
    }

    /**
     * The lift's form as its confirm sends it on: the reopening announcement, everyone on the website, text
     * ticked, ending a week on, with the form's key and the closure's tag.
     *
     * @return array<string, mixed>
     */
    private static function lifting(): array
    {
        return ['title' => 'Open again', 'body' => 'The space is open.', 'endsAt' => self::typed(self::at('+7 days')), 'websiteVisibility' => 'everyone',
            'channels' => ['text' => '1'], 'etag' => self::TAG, IdempotencyKeys::FIELD => self::KEY];
    }

    /**
     * The fields the sessions' page sends, with a mix of choices.
     *
     * @return array<string, mixed>
     */
    private static function chosen(): array
    {
        return [...self::period(), ...self::announced(), 'choices' => [self::FIRST => 'cancel', self::SECOND => 'askInstructor', self::THIRD => 'cancel']];
    }

    /**
     * A moment as the API is sent it, from a typed one.
     *
     * @param  string  $relative  How far from now.
     */
    private static function sentMoment(string $relative): string
    {
        return (new \DateTimeImmutable(self::typed(self::at($relative)), new \DateTimeZone(self::ZONE)))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * The dialog's answer, once the dialog was drawn.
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
     * Script a reauthentication begun and answered.
     */
    private function scriptReauthentication(): void
    {
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, ['id' => 'AgainAgainAgainAgain02', 'etag' => '"rf91b3229d6a379be7ae68c9fc4d5ee32"', 'action' => 'Declare a closure.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->respond('POST', '/api/v1/frontendReauthentications/AgainAgainAgainAgain02/answers', 204);
    }

    public function test_the_menu_offers_closures_to_a_person_who_may_read_them(): void
    {
        $this->holding(PermissionKey::EventsClosureView);
        $this->api->respond('GET', self::CLOSURES, 200, A::list([]));

        $page = $this->get('/admin/closures');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Closures');
    }

    public function test_the_menu_does_not_offer_closures_without_the_permission(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->api->respond('GET', self::EVENTS, 200, A::list([]));

        $page = $this->get('/admin/sessions');

        self::assertMenuOffers($page, 'Sessions');
        self::assertMenuDisables($page, 'Closures');
    }

    public function test_the_list_is_a_table_newest_first_with_declare_a_closure_for_who_may_declare(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureCreate, PermissionKey::EventsClosureLift, PermissionKey::MessagesBroadcastSend, PermissionKey::MessagesAnnouncementCreate, PermissionKey::MessagesAnnouncementDelete, PermissionKey::MessagesAnnouncementEdit, PermissionKey::MessagesBroadcastCancelSend);
        $this->api->respond('GET', self::CLOSURES, 200, A::list([
            self::closure('declared', ['reason' => 'Sample reason new']),
            self::closure('lifted', ['id' => A::id('older'), 'etag' => '"r0007bd8a3023a91113bd25f407632b0c"', 'reason' => 'Sample reason old']),
        ], 'nextClosures'));

        $page = $this->get('/admin/closures');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['>From</th>', '>Until</th>', '>Reason</th>', '>Status</th>'], false);
        $page->assertSeeInOrder(['Sample reason new', 'Declared', 'Sample reason old', 'Lifted']);
        $page->assertSee('href="http://localhost/admin/closures/'.A::id('closure').'?from=%2Fadmin%2Fclosures"', false)->assertSee('href="http://localhost/admin/closures/'.A::id('older').'?from=%2Fadmin%2Fclosures"', false);
        $page->assertSee(self::shown(self::at('+1 day')));
        $page->assertSee('<a class="btn btn-primary" href="http://localhost/admin/closures/new" data-testid="declareClosure">Declare a closure</a>', false);
        $page->assertSee('href="http://localhost/admin/closures?cursor=nextClosures"', false);
    }

    public function test_an_empty_list_says_no_closures_and_draws_declare_disabled_for_who_may_not_declare(): void
    {
        $this->holding(PermissionKey::EventsClosureView);
        $this->api->respond('GET', self::CLOSURES, 200, A::list([]));

        $page = $this->get('/admin/closures');

        self::assertAdminPage($page);
        $page->assertSee('data-testid="noClosures"', false)->assertSee('No closures')->assertDontSee('/admin/closures/new', false)->assertDontSee('<table class="table', false);
        self::assertControlDisabled($page, 'declareClosure');
    }

    public function test_the_pages_drawn_with_the_view_permission_alone_leave_out_no_control(): void
    {
        $this->assertControlsDisabledNotLeftOut('/admin/closures', [PermissionKey::EventsClosureView], function (): void {
            $this->api->respond('GET', self::CLOSURES, 200, A::list([self::closure()]));
        });
        $this->assertControlsDisabledNotLeftOut('/admin/closures/'.A::id('closure'), [PermissionKey::EventsClosureView], function (): void {
            $this->api->respond('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure());
            $this->api->respond('GET', self::EVENTS, 200, A::list([]));
        });
    }

    public function test_the_period_page_asks_from_until_and_reason_and_no_announcement(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureCreate, PermissionKey::EventsClosureLift, PermissionKey::MessagesBroadcastSend, PermissionKey::MessagesAnnouncementCreate, PermissionKey::MessagesAnnouncementDelete, PermissionKey::MessagesAnnouncementEdit, PermissionKey::MessagesBroadcastCancelSend);

        $page = $this->get('/admin/closures/new');

        self::assertAdminPage($page);
        $page->assertSee('action="http://localhost/admin/closures/new/sessions"', false);
        $page->assertSeeInOrder(['>From</label>', 'type="datetime-local"', 'name="startsAt"', '>Until</label>', 'type="datetime-local"', 'name="endsAt"', '>Reason</label>', '>Continue to step 2</button>'], false);
        $page->assertDontSee('>Announcement</label>', false)->assertDontSee('<textarea', false)->assertDontSee('data-mh-modal-body', false);
    }

    public function test_the_events_page_lists_the_periods_published_events_in_order_each_at_keep_and_carries_the_period(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureCreate, PermissionKey::EventsClosureLift, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptPeriodEvents();
        $this->scriptTransports();

        $page = $this->post('/admin/closures/new/sessions', self::period());

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Sample session one', self::shown(self::at('+2 days')), '>3<', 'Sample session two', '>5<', 'Sample session three', '>4<'], false);
        $page->assertDontSee('Sample session outside')->assertDontSee('Sample draft');
        $html = (string) $page->getContent();
        foreach ([self::FIRST, self::SECOND, self::THIRD] as $id) {
            $this->assertMatchesRegularExpression('#name="choices\['.$id.'\]" value="keep" checked#', $html);
        }
        foreach (self::period() as $field => $value) {
            $page->assertSee('<input type="hidden" name="'.$field.'" value="'.e($value).'">', false);
        }
        $page->assertSee('action="http://localhost/admin/closures/new/review"', false)->assertSee('>Continue to step 3</button>', false);
        $page->assertSeeInOrder(['>Keep all</button>', '>Cancel all</button>', '>Ask all instructors</button>'], false);
        $query = $this->api->callsTo('GET', self::EVENTS)[0]['query'];
        $this->assertSame([(new \DateTimeImmutable(self::at('+1 day')))->setTimezone(new \DateTimeZone(self::ZONE))->modify('-1 day')->format('Y-m-d'), (new \DateTimeImmutable(self::at('+5 days')))->setTimezone(new \DateTimeZone(self::ZONE))->format('Y-m-d')], [$query['from'], $query['until']]);
    }

    public function test_the_events_page_draws_the_announcement_filled_from_the_period_and_the_reason_with_everyone_and_each_transports_ticks(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureCreate, PermissionKey::EventsClosureLift, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptPeriodEvents();
        $this->scriptTransports();

        $page = $this->post('/admin/closures/new/sessions', [...self::period(), 'title' => '', 'body' => '', 'websiteVisibility' => 'signedIn']);

        $html = (string) $page->assertOk()->getContent();
        $page->assertSeeInOrder(['Sample session three', 'Announcement', '>Title</label>', '>Body</label>', 'Website', 'Everyone', 'Signed in only', 'Send to',
            'Sample mail', 'Email: members in good standing', 'Text: members who agreed to texts', 'Sample chat', '#general', 'Pinned destinations', '>Continue to step 3</button>'], false);
        $title = ClosureWords::closedTitle(self::shown(self::sentMoment('+1 day')), self::shown(self::sentMoment('+5 days')));
        $this->assertMatchesRegularExpression('#id="declareClosure-title" name="title"\s+value="'.preg_quote(e($title), '#').'"#', $html);
        $this->assertMatchesRegularExpression('#name="body" rows="8"[^>]*>A storm is coming\.</textarea>#', $html);
        $this->assertMatchesRegularExpression('#name="websiteVisibility" value="everyone" checked#', $html);
        $this->assertDoesNotMatchRegularExpression('#name="(channels\[email\]|channels\[text\]|destinations\[\]|pinnedDestinations\[\])"[^>]* checked#', $html, 'Nothing is ticked.');
        $this->assertStringNotContainsString('name="announcementStarts"', $html);
        $this->assertStringNotContainsString('data-testid="announcementEnds"', $html);
        $this->assertStringNotContainsString('<input type="hidden" name="title"', $html, 'The announcement is carried by its own fields here.');
    }

    public function test_a_set_all_button_keeps_what_was_typed_and_ticked_in_the_announcement(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureCreate, PermissionKey::EventsClosureLift, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptPeriodEvents();
        $this->scriptTransports();

        $html = (string) $this->post('/admin/closures/new/sessions', [...self::period(), ...self::announced(), 'all' => 'cancel'])->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#name="choices\['.self::FIRST.'\]" value="cancel" checked#', $html);
        $this->assertStringContainsString('value="Closed for the storm"', $html);
        $this->assertMatchesRegularExpression('#name="body" rows="8"[^>]*>The space is closed\.'."\n".'Stay safe\.</textarea>#', $html);
        $this->assertStringContainsString('name="channels[email]" value="1" checked', $html);
        $this->assertMatchesRegularExpression('#C0001[^>]*" checked data-testid="tickPlace"#', $html);
        $this->assertDoesNotMatchRegularExpression('#C0001[^>]*" checked data-testid="tickPin"#', $html);
    }

    public function test_ask_the_instructor_is_not_offered_for_an_event_with_no_instructor(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureCreate, PermissionKey::EventsClosureLift, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptPeriodEvents();
        $this->scriptTransports();

        $html = (string) $this->post('/admin/closures/new/sessions', self::period())->getContent();

        $this->assertStringContainsString('name="choices['.self::FIRST.']" value="askInstructor"', $html);
        $this->assertStringNotContainsString('name="choices['.self::THIRD.']" value="askInstructor"', $html);
        $this->assertStringContainsString('name="choices['.self::THIRD.']" value="cancel"', $html);
    }

    public function test_the_three_buttons_set_every_row_and_ask_all_instructors_leaves_an_event_with_none_as_it_was(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureCreate, PermissionKey::EventsClosureLift, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptPeriodEvents();
        $this->scriptTransports();

        $canceled = (string) $this->post('/admin/closures/new/sessions', [...self::period(), 'all' => 'cancel'])->getContent();
        $asked = (string) $this->post('/admin/closures/new/sessions', [...self::chosen(), 'all' => 'askInstructor'])->getContent();
        $kept = (string) $this->post('/admin/closures/new/sessions', [...self::chosen(), 'all' => 'keep'])->getContent();

        foreach ([self::FIRST, self::SECOND, self::THIRD] as $id) {
            $this->assertMatchesRegularExpression('#name="choices\['.$id.'\]" value="cancel" checked#', $canceled);
            $this->assertMatchesRegularExpression('#name="choices\['.$id.'\]" value="keep" checked#', $kept);
        }
        $this->assertMatchesRegularExpression('#name="choices\['.self::FIRST.'\]" value="askInstructor" checked#', $asked);
        $this->assertMatchesRegularExpression('#name="choices\['.self::SECOND.'\]" value="askInstructor" checked#', $asked);
        $this->assertMatchesRegularExpression('#name="choices\['.self::THIRD.'\]" value="cancel" checked#', $asked);
    }

    public function test_the_check_counts_the_choices_says_where_the_announcement_goes_and_carries_everything_with_a_key(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureCreate, PermissionKey::EventsClosureLift, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::MessagesBroadcastSend, PermissionKey::MessagesAnnouncementCreate, PermissionKey::MessagesAnnouncementDelete, PermissionKey::MessagesAnnouncementEdit, PermissionKey::MessagesBroadcastCancelSend);
        $this->scriptPeriodEvents();

        $page = $this->post('/admin/closures/new/review', self::chosen());

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['2 sessions canceled, 7 registrations canceled and refunded where owed', 'The instructors of 1 session are asked to decide',
            'It is shown from now until '.self::shown(self::sentMoment('+5 days')).'.', 'It is shown on the website to everyone, visitors included.',
            'It is sent by email to every member in good standing.', 'It is posted to #general on Sample chat.',
            '>Announcement<', 'Closed for the storm', 'The space is closed.', 'Stay safe.', '>From<', self::shown(self::sentMoment('+1 day')), '>Until<', '>Reason<', 'A storm is coming.'], false);
        $page->assertDontSee('Every member is told');
        $page->assertSee('action="http://localhost/admin/closures"', false)->assertSee('>Declare the closure</button>', false);
        $page->assertSee('formaction="http://localhost/admin/closures/new/sessions">Back</button>', false);
        foreach (self::chosen()['choices'] as $id => $choice) {
            $page->assertSee('<input type="hidden" name="choices['.$id.']" value="'.$choice.'">', false);
        }
        $page->assertSee('<input type="hidden" name="startsAt" value="'.self::period()['startsAt'].'">', false);
        $page->assertSee('<input type="hidden" name="title" value="Closed for the storm">', false);
        $page->assertSee('<input type="hidden" name="channels[email]" value="1">', false);
        $page->assertSee('<input type="hidden" name="destinations[]" value="'.e(self::general()->value()).'">', false);
        $page->assertDontSee('name="startsAtShown"', false);
        $this->assertSame(1, preg_match_all('#<input type="hidden" name="'.IdempotencyKeys::FIELD.'" value="[0-9a-f]{32}">#', (string) $page->getContent()), 'One key, the closure\'s.');
    }

    public function test_declaring_sends_the_period_the_announcement_with_its_ticks_and_each_event_not_kept_with_the_key_and_the_page_says_so_once(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureCreate, PermissionKey::EventsClosureLift, PermissionKey::MessagesBroadcastSend, PermissionKey::MessagesAnnouncementCreate, PermissionKey::MessagesAnnouncementDelete, PermissionKey::MessagesAnnouncementEdit, PermissionKey::MessagesBroadcastCancelSend);
        $this->scriptPeriodEvents();
        $this->api->respond('POST', self::CLOSURES, 201, self::closure());
        $this->api->fallback('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure());
        $send = [...self::chosen(), 'choices' => [self::FIRST => 'cancel', self::SECOND => 'keep', self::THIRD => 'cancel'], IdempotencyKeys::FIELD => self::KEY];

        $this->post('/admin/closures', $send)->assertStatus(303)->assertRedirect('http://localhost/admin/closures/'.A::id('closure'))->assertSessionMissing(AdminFeedback::DONE);

        $sent = $this->api->callsTo('POST', self::CLOSURES);
        $this->assertCount(1, $sent);
        $this->assertSame([
            'startsAt' => self::sentMoment('+1 day'),
            'endsAt' => self::sentMoment('+5 days'),
            'reason' => 'A storm is coming.',
            'announcement' => ['title' => 'Closed for the storm', 'body' => "The space is closed.\nStay safe.", 'websiteVisibility' => 'everyone', 'channels' => ['email'], 'destinations' => [['pluginId' => A::id('chat'), 'destination' => 'C0001']]],
            'sessions' => [['sessionId' => self::FIRST, 'action' => 'cancel'], ['sessionId' => self::THIRD, 'action' => 'cancel']],
        ], $sent[0]['body']);
        $this->assertSame(self::KEY, $sent[0]['headers']['Idempotency-Key']);
        $this->get('/admin/closures/'.A::id('closure'))->assertDontSee('data-testid="done"', false);
        $this->get('/admin/closures/'.A::id('closure'))->assertDontSee('Closure declared');
    }

    public function test_declaring_leads_to_the_reauthentication_and_its_answer_sends_the_declaration_once(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureCreate, PermissionKey::EventsClosureLift, PermissionKey::MessagesBroadcastSend, PermissionKey::MessagesAnnouncementCreate, PermissionKey::MessagesAnnouncementDelete, PermissionKey::MessagesAnnouncementEdit, PermissionKey::MessagesBroadcastCancelSend);
        $this->scriptPeriodEvents();
        $this->api->respond('POST', self::CLOSURES, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->scriptReauthentication();
        $this->api->respond('POST', self::CLOSURES, 201, self::closure());
        $send = [...self::chosen(), IdempotencyKeys::FIELD => self::KEY];

        $this->post('/admin/closures', $send)->assertStatus(303);
        $this->post('/admin/closures', [...$send, ...$this->confirmed()])->assertRedirect('http://localhost/admin/closures/'.A::id('closure'))->assertSessionMissing(AdminFeedback::DONE);

        $calls = $this->api->callsTo('POST', self::CLOSURES);
        $this->assertCount(2, $calls);
        $this->assertSame([self::KEY, self::KEY], array_map(static fn (array $call): string => $call['headers']['Idempotency-Key'], $calls));
        $this->assertSame($calls[0]['body'], $calls[1]['body']);
        $reauthentication = $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body'];
        $this->assertIsArray($reauthentication);
        $this->assertSame('declareClosure', $reauthentication['operationId']);
    }

    public function test_the_check_keeps_the_key_it_sent_after_the_key_was_used_already_with_other_details(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureCreate, PermissionKey::EventsClosureLift, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::MessagesBroadcastSend, PermissionKey::MessagesAnnouncementCreate, PermissionKey::MessagesAnnouncementDelete, PermissionKey::MessagesAnnouncementEdit, PermissionKey::MessagesBroadcastCancelSend);
        $this->scriptPeriodEvents();
        $this->api->respond('POST', self::CLOSURES, 409, A::refusal('idempotencyKeyReused', 'That was already sent with different details.'));

        $page = $this->post('/admin/closures', [...self::chosen(), IdempotencyKeys::FIELD => self::KEY]);

        $page->assertSee('data-testid="closureCheck"', false)->assertSee('That was already sent with different details.');
        $page->assertSee('<input type="hidden" name="'.IdempotencyKeys::FIELD.'" value="'.self::KEY.'">', false);
    }

    public function test_a_refusal_of_the_period_is_drawn_on_the_period_page_on_its_field_with_what_was_typed(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureCreate, PermissionKey::EventsClosureLift, PermissionKey::MessagesBroadcastSend, PermissionKey::MessagesAnnouncementCreate, PermissionKey::MessagesAnnouncementDelete, PermissionKey::MessagesAnnouncementEdit, PermissionKey::MessagesBroadcastCancelSend);
        $this->scriptPeriodEvents();
        $this->api->respond('POST', self::CLOSURES, 400, A::refusal('invalidArgument', 'Some of what was entered needs another look.', ['endsAt' => 'A closure lasts at most 366 days.']));

        $page = $this->post('/admin/closures', [...self::chosen(), IdempotencyKeys::FIELD => self::KEY]);

        self::assertAdminPage($page, 400);
        $page->assertSee('data-testid="closurePeriod"', false)->assertSee('Some of what was entered needs another look.')->assertSee('A closure lasts at most 366 days.');
        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="declareClosure-endsAt"/', (string) $page->getContent());
        $page->assertSee('value="'.self::period()['startsAt'].'"', false)->assertSee('value="A storm is coming."', false);
        $page->assertSee('<input type="hidden" name="choices['.self::SECOND.']" value="askInstructor">', false);
        $page->assertSee('<input type="hidden" name="title" value="Closed for the storm">', false);
    }

    public function test_a_refusal_of_an_event_is_drawn_on_the_events_page_naming_the_event_by_its_title(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureCreate, PermissionKey::EventsClosureLift, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::MessagesBroadcastSend, PermissionKey::MessagesAnnouncementCreate, PermissionKey::MessagesAnnouncementDelete, PermissionKey::MessagesAnnouncementEdit, PermissionKey::MessagesBroadcastCancelSend);
        $this->scriptPeriodEvents();
        $this->scriptTransports();
        $this->api->respond('POST', self::CLOSURES, 422, A::refusal('unknownReference', 'One of the sessions cannot be closed.', ['sessions.1.sessionId' => 'That session is not in the period.']));
        $this->api->respond('GET', self::EVENTS.'/'.self::SECOND, 200, self::sessionAnswer(self::SECOND, 'Sample session two', '+3 days', 5, true));

        $page = $this->post('/admin/closures', [...self::chosen(), IdempotencyKeys::FIELD => self::KEY]);

        self::assertAdminPage($page, 422);
        $page->assertSee('data-testid="closureSessions"', false)->assertSee('One of the sessions cannot be closed.')->assertSee('Sample session two: That session is not in the period.');
        $this->assertMatchesRegularExpression('#name="choices\['.self::THIRD.'\]" value="cancel" checked#', (string) $page->getContent());
    }

    public function test_a_refusal_of_the_announcement_is_drawn_on_the_events_page_on_its_field_with_what_was_typed(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureCreate, PermissionKey::EventsClosureLift, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::MessagesBroadcastSend, PermissionKey::MessagesAnnouncementCreate, PermissionKey::MessagesAnnouncementDelete, PermissionKey::MessagesAnnouncementEdit, PermissionKey::MessagesBroadcastCancelSend);
        $this->scriptPeriodEvents();
        $this->scriptTransports();
        $this->api->respond('POST', self::CLOSURES, 400, A::refusal('invalidArgument', 'Some of what was entered needs another look.', [
            'announcement.body' => 'A text carries the title and the body together, in at most 1600 characters.',
            'announcement.destinations.0.destination' => 'Choose a destination the chat service lists.',
        ]));

        $page = $this->post('/admin/closures', [...self::chosen(), IdempotencyKeys::FIELD => self::KEY]);

        self::assertAdminPage($page, 400);
        $html = (string) $page->getContent();
        $page->assertSee('data-testid="closureSessions"', false);
        $this->assertMatchesRegularExpression('#class="form-control is-invalid" id="declareClosure-body".*A text carries the title and the body together, in at most 1600 characters\.#s', $html);
        $this->assertSame(1, substr_count($html, 'A text carries the title and the body together'), 'Said on Body alone.');
        $page->assertSeeInOrder(['Some of what was entered needs another look.', 'Choose a destination the chat service lists.', 'data-testid="closureAnnouncement"'], false);
        $this->assertStringContainsString('value="Closed for the storm"', $html);
        $this->assertStringContainsString('name="channels[email]" value="1" checked', $html);
        $this->assertMatchesRegularExpression('#name="choices\['.self::FIRST.'\]" value="cancel" checked#', $html);
    }

    /**
     * Who holds what, and what Declare and Lift then say: nothing, enabled; the closure's permission alone;
     * neither.
     *
     * @return array<string, array{0: list<PermissionKey>, 1: ?string}>
     */
    public static function declarers(): array
    {
        return [
            'both' => [[PermissionKey::EventsClosureCreate, PermissionKey::EventsClosureLift, PermissionKey::MessagesBroadcastSend, PermissionKey::MessagesAnnouncementCreate, PermissionKey::MessagesAnnouncementDelete, PermissionKey::MessagesAnnouncementEdit, PermissionKey::MessagesBroadcastCancelSend], null],
            'the closure\'s alone' => [[PermissionKey::EventsClosureCreate, PermissionKey::EventsClosureLift], ClosureWords::NEEDS_ANNOUNCEMENTS],
            'neither' => [[], NoPermission::WORDS],
        ];
    }

    /**
     * @param  list<PermissionKey>  $held  The permissions held beside reading closures and sessions.
     * @param  ?string  $words  What each control says where it is drawn disabled; null where it is enabled.
     */
    #[DataProvider('declarers')]
    public function test_declare_and_lift_are_enabled_with_both_permissions_and_drawn_disabled_with_the_closures_alone_or_neither(array $held, ?string $words): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, ...$held);
        $this->api->fallback('GET', self::CLOSURES, 200, A::list([self::closure()]));
        $this->api->fallback('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure());
        $this->api->fallback('GET', self::EVENTS, 200, A::list([]));

        $pages = [
            'declareClosure' => (string) $this->get('/admin/closures')->assertOk()->getContent(),
            'declareTheClosure' => (string) $this->post('/admin/closures/new/review', self::chosen())->assertOk()->getContent(),
            'liftClosure' => (string) $this->get('/admin/closures/'.A::id('closure'))->assertOk()->getContent(),
        ];

        foreach ($pages as $testid => $html) {
            if ($words === null) {
                $this->assertMatchesRegularExpression('#<(a|button) [^>]*data-testid="'.$testid.'"#', $html, $testid);
                $this->assertDoesNotMatchRegularExpression('#<button type="button"[^>]*disabled[^>]*data-testid="'.$testid.'"#', $html, $testid);
            } else {
                InPlace::assertDisabledIn($html, $testid, $words);
            }
        }
    }

    public function test_a_declared_closure_shows_its_facts_its_announcement_its_events_as_they_stand_and_lift_the_closure(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureCreate, PermissionKey::EventsClosureLift, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::MessagesBroadcastSend, PermissionKey::MessagesAnnouncementCreate, PermissionKey::MessagesAnnouncementDelete, PermissionKey::MessagesAnnouncementEdit, PermissionKey::MessagesBroadcastCancelSend, PermissionKey::MessagesBroadcastView);
        $this->api->respond('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure());
        $this->api->respond('GET', self::EVENTS, 200, A::list([
            self::sessionAnswer(self::FIRST, 'Sample session one', '+2 days', 3, true, 'canceled'),
            self::sessionAnswer(self::SECOND, 'Sample session two', '+3 days', 5, true),
        ]));

        $page = $this->get('/admin/closures/'.A::id('closure'));

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['>From<', self::shown(self::at('+1 day')), '>Until<', self::shown(self::at('+5 days')), '>Status<', 'Declared', '>Reason<', 'A storm is coming.', '>Declared by<', 'Sample Board Member',
            '>Announcement<', 'href="http://localhost/admin/announcements/'.A::id('announcement').'" data-testid="openAnnouncement">Open the announcement</a>',
        ], false);
        $head = InPlace::part((string) $page->getContent(), 'closureHead');
        $this->assertStringContainsString('<h1 class="page-title">Closure: A storm is coming.</h1>', $head);
        $this->assertStringContainsString('data-testid="closureStatus">Declared</span>', $head);
        $this->assertStringContainsString('href="'.self::page().'/reopening/new" data-testid="liftClosure">Lift the closure</a>', $head, 'Lift the closure stands where Save would, a link to its page.');
        $this->assertStringNotContainsString('data-testid="save"', $head, 'A closure has no field, so no Save.');
        $this->assertStringNotContainsString('data-testid="more"', $head, 'Nor More, since it has one act.');
        $this->assertStringContainsString('Back to Closures', $head, 'Opened alone, Back leads to the list.');
        $page->assertSeeInOrder(['href="http://localhost/admin/sessions/'.self::FIRST.'">Sample session one</a>', 'Canceled', 'href="http://localhost/admin/sessions/'.self::SECOND.'">Sample session two</a>', 'Published'], false);
        $page->assertDontSee('Lifted by')->assertDontSee('Reopening announcement')->assertDontSee('<textarea', false)->assertDontSee('name="'.IdempotencyKeys::FIELD.'"', false);
    }

    public function test_the_announcements_links_lead_to_them_for_a_person_who_may_not_read_broadcasts_since_an_announcements_read_is_public(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->api->respond('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure('lifted', ['liftedAt' => self::at('-10 minutes'), 'reopeningAnnouncementId' => A::id('reopening')]));
        $this->api->respond('GET', self::EVENTS, 200, A::list([]));

        $html = (string) $this->get('/admin/closures/'.A::id('closure'))->assertOk()->getContent();

        $this->assertStringContainsString('>Reopening announcement<', $html);
        $this->assertStringContainsString('href="http://localhost/admin/announcements/'.A::id('reopening').'" data-testid="openReopeningAnnouncement"', $html);
        $this->assertStringContainsString('data-testid="openAnnouncement">Open the announcement</a>', $html);
    }

    public function test_a_closure_of_200_days_reads_its_events_as_one_list_page_by_page_each_once(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->api->respond('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure(fields: ['endsAt' => self::at('+201 days')]));
        $this->api->respond('GET', self::EVENTS, 200, A::list([self::sessionAnswer(self::FIRST, 'Sample session one', '+2 days', 3, true)], 'nextPageOfEvents'));
        $this->api->respond('GET', self::EVENTS, 200, A::list([self::sessionAnswer(self::SECOND, 'Sample session two', '+150 days', 5, true)]));

        $page = $this->get('/admin/closures/'.A::id('closure'));

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        foreach ([self::FIRST, self::SECOND] as $id) {
            $this->assertSame(1, substr_count($html, 'href="http://localhost/admin/sessions/'.$id.'"'), 'Each session is listed once.');
        }
        $zone = new \DateTimeZone(self::ZONE);
        $span = [(new \DateTimeImmutable(self::at('+1 day')))->setTimezone($zone)->modify('-1 day')->format('Y-m-d'), (new \DateTimeImmutable(self::at('+201 days')))->setTimezone($zone)->format('Y-m-d')];
        $calls = $this->api->callsTo('GET', self::EVENTS);
        $this->assertCount(2, $calls, 'The two pages, and no part of the span asked apart.');
        foreach ($calls as $call) {
            $this->assertSame($span, [$call['query']['from'], $call['query']['until']], 'Each page asks the whole span.');
        }
        $this->assertArrayNotHasKey('cursor', $calls[0]['query']);
        $this->assertSame('nextPageOfEvents', $calls[1]['query']['cursor']);
    }

    public function test_the_events_card_draws_its_refusal_where_the_roles_powers_are_not_live_and_reads_no_event(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->fallback('GET', '/api/v1/tokens/current', 200, ['rolePowersLive' => false] + A::currentToken($this->personId, $this->signInSessionId, [PermissionKey::EventsClosureView->value, PermissionKey::EventsSessionView->value, PermissionKey::EventsSessionPublisherView->value]));
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization(self::ZONE));
        $this->api->respond('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());

        $page = $this->get('/admin/closures/'.A::id('closure'));

        self::assertAdminPage($page);
        $page->assertSee('A storm is coming.')->assertSee('data-code="secondFactorNeeded"', false)->assertSee('Verify with your second factor to use this role');
        $page->assertDontSee('data-testid="noPeriodEvents"', false);
        $this->assertSame([], $this->api->callsTo('GET', self::EVENTS), 'No session is read.');
    }

    public function test_an_ended_closure_draws_lift_disabled_for_who_may_not_declare(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->api->respond('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure('ended', ['declaredBy' => null]));
        $this->api->respond('GET', self::EVENTS, 200, A::list([]));

        $page = $this->get('/admin/closures/'.A::id('closure'));

        self::assertAdminPage($page);
        $page->assertSee('data-testid="state">Ended</span>', false)->assertSee('No sessions in this period');
        $page->assertDontSee('Declared by')->assertDontSee('/reopening/new', false);
        self::assertControlDisabled($page, 'liftClosure');
    }

    public function test_a_lifted_closure_shows_when_by_whom_and_its_reopening_announcement_and_no_lift(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureCreate, PermissionKey::EventsClosureLift, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::MessagesBroadcastSend, PermissionKey::MessagesAnnouncementCreate, PermissionKey::MessagesAnnouncementDelete, PermissionKey::MessagesAnnouncementEdit, PermissionKey::MessagesBroadcastCancelSend, PermissionKey::MessagesBroadcastView);
        $this->api->respond('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure('lifted', [
            'liftedAt' => self::at('-10 minutes'),
            'liftedBy' => A::personSummary('chair', 'Sample Chair'),
            'reopeningAnnouncementId' => A::id('reopening'),
        ]));
        $this->api->respond('GET', self::EVENTS, 200, A::list([]));

        $page = $this->get('/admin/closures/'.A::id('closure'));

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Lifted', '>Lifted<', self::shown(self::at('-10 minutes')), '>Lifted by<', 'Sample Chair',
            '>Reopening announcement<', 'href="http://localhost/admin/announcements/'.A::id('reopening').'" data-testid="openReopeningAnnouncement">Open the announcement</a>'], false);
        $page->assertSee('No sessions in this period');
        $page->assertDontSee('data-testid="liftClosure"', false)->assertDontSee('/reopening/new', false);
    }

    public function test_a_closure_opened_from_the_list_steps_through_it_and_lift_and_its_page_keep_where_it_was_opened_from(): void
    {
        $this->holding(...self::LIFTER);
        $this->api->fallback('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure());
        $this->api->respond('GET', self::EVENTS, 200, A::list([]));
        $this->api->respond('GET', self::CLOSURES.'/'.A::id('closure').'/neighbors', 200, [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => A::id('newer'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Sample reason newer'],
            'next' => ['id' => A::id('older'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Sample reason older'],
            'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ]);
        $this->scriptTransports();
        $kept = ListUrl::FIELD.'='.rawurlencode('/admin/closures');

        $html = (string) $this->get(self::page().'?'.$kept)->assertOk()->getContent();
        $lift = (string) $this->get(self::page().'/reopening/new?'.$kept)->assertOk()->getContent();

        $head = InPlace::part($html, 'closureHead');
        $this->assertStringContainsString('href="/admin/closures" title="Back to the list" data-testid="back"', $head);
        $this->assertStringContainsString('href="'.url('/admin/closures/'.A::id('newer')).'?'.$kept.'" rel="prev"', $head);
        $this->assertStringContainsString('href="'.url('/admin/closures/'.A::id('older')).'?'.$kept.'" rel="next"', $head);
        $this->assertStringContainsString('2 of 3', $head);
        $this->assertSame([], $this->api->callsTo('GET', self::CLOSURES.'/'.A::id('closure').'/neighbors')[0]['query'], 'The list takes no filter, so none is sent.');
        $this->assertStringContainsString('href="'.self::page().'/reopening/new?'.$kept.'" data-testid="liftClosure"', $head, 'Lift the closure keeps where the page was opened from.');
        $this->assertStringContainsString('href="'.self::page().'?'.$kept.'" title="Back to the closure" data-testid="back"', InPlace::part($lift, 'liftHead'), 'The act\'s page goes back to the closure as it was opened.');
        $this->assertStringContainsString('action="'.self::page().'/reopening/review?'.$kept.'"', $lift);
    }

    public function test_the_lift_page_asks_the_reopening_announcement_with_ends_alone_filled_open_again_for_everyone_with_a_key_and_the_tag(): void
    {
        $this->holding(...self::LIFTER);
        $this->api->respond('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure());
        $this->scriptTransports();

        $page = $this->get(self::page().'/reopening/new')->assertOk();

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $page->assertDontSee('data-mh-modal-body', false);
        $head = InPlace::part($html, 'liftHead');
        $this->assertStringContainsString('<h1 class="page-title">Lift the closure</h1>', $head);
        $this->assertStringContainsString('form="liftClosureForm" id="liftHeadSave" data-mh-record-save="" data-testid="save">Lift the closure</button>', $head, 'The act\'s own words stand where Save would.');
        $this->assertStringContainsString('href="'.self::page().'" title="Back to the closure" data-testid="back"', $head);
        $this->assertStringNotContainsString('data-testid="more"', $head);
        $this->assertStringNotContainsString('data-testid="discard"', $head);
        $page->assertSeeInOrder(['data-testid="liftLine">For the closure from', 'Reopening announcement', '>Title</label>', '>Body</label>', '>Ends</label>', 'Website', 'Everyone', 'Send to', 'Sample mail', 'Email: members in good standing', 'Sample chat', '#general', 'Pinned destinations'], false);
        $this->assertMatchesRegularExpression('#id="liftClosure-title" name="title"\s+value="Open again"#', $html);
        $this->assertMatchesRegularExpression('#name="body" rows="8"[^>]*></textarea>#', $html);
        $this->assertMatchesRegularExpression('#id="liftClosure-endsAt" name="endsAt"\s+value=""[^>]*required#', $html);
        $this->assertStringNotContainsString('name="startsAt"', $html);
        $this->assertMatchesRegularExpression('#name="websiteVisibility" value="everyone" checked#', $html);
        $this->assertDoesNotMatchRegularExpression('#type="checkbox"[^>]* checked#', $html, 'Nothing is ticked.');
        $this->assertSame(1, preg_match_all('/name="idempotencyKey" value="[0-9a-f]{32}"/', $html), 'The form carries one key.');
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', $html);
        $this->assertStringContainsString('action="'.self::page().'/reopening/review" data-mh-page data-testid="liftForm"', $html, 'The form is sent as a page, to the review.');
    }

    public function test_the_lift_page_is_drawn_disabled_with_the_kits_words_for_who_may_not_lift(): void
    {
        $this->holding(PermissionKey::EventsClosureView);
        $this->api->respond('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure());
        $this->scriptTransports();

        $html = (string) $this->get(self::page().'/reopening/new')->assertOk()->getContent();

        InPlace::assertDisabledIn(InPlace::part($html, 'liftHead'), 'save');
        $this->assertStringContainsString('<fieldset disabled class="mh-record__fields">', $html);
        $this->assertStringContainsString('data-testid="liftNoPermission">'.NoPermission::WORDS.'</div>', $html);
    }

    public function test_the_lift_page_of_a_closure_lifted_already_goes_to_its_page(): void
    {
        $this->holding(...self::LIFTER);
        $this->api->respond('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure('lifted', ['liftedAt' => self::at('-1 minute'), 'reopeningAnnouncementId' => A::id('reopening')]));

        $this->get(self::page().'/reopening/new')->assertRedirect(self::page());
    }

    public function test_an_empty_ends_is_drawn_on_the_lift_page_with_what_was_typed_and_no_review(): void
    {
        $this->holding(...self::LIFTER);
        $this->api->fallback('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure());
        $this->scriptTransports();

        $this->post(self::page().'/reopening/review?'.self::kept(), [...self::lifting(), 'endsAt' => ''])->assertRedirect(self::page().'/reopening/new?'.self::kept());
        $html = (string) $this->get(self::page().'/reopening/new?'.self::kept())->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#class="form-control is-invalid" id="liftClosure-endsAt".*Give the date and time it ends\.#s', $html);
        $this->assertMatchesRegularExpression('#name="body" rows="8"[^>]*>The space is open\.</textarea>#', $html);
        $this->assertStringContainsString('name="channels[text]" value="1" checked', $html);
        $this->assertStringContainsString('name="idempotencyKey" value="'.self::KEY.'"', $html, 'The form keeps its key.');
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', $html, 'And the tag.');
        $this->assertSame([], $this->api->callsTo('POST', self::liftPath()), 'Nothing is lifted.');
    }

    public function test_the_lift_review_names_the_title_until_when_and_each_tick_and_carries_the_form_its_key_and_the_tag(): void
    {
        $this->holding(...self::LIFTER);
        $calls = count($this->api->calls);

        $page = $this->post(self::page().'/reopening/review?'.self::kept(), self::lifting())->assertOk();

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Lift the closure?', 'Nothing is lifted yet.', 'Open again', 'It is shown from now until '.self::shown(self::sentMoment('+7 days')).'.',
            'It is shown on the website to everyone, visitors included.', 'It is sent by text to every member who agreed to texts.', '>Lift the closure</button>', '>Back</button>'], false);
        $page->assertSee('action="'.self::page().'/reopening/new?'.self::kept().'" data-mh-page data-testid="liftReview"', false);
        $page->assertSee('<input type="hidden" name="from" value="/admin/closures">', false);
        $page->assertSee('<input type="hidden" name="idempotencyKey" value="'.self::KEY.'">', false);
        $page->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
        $page->assertSee('<input type="hidden" name="endsAt" value="'.self::lifting()['endsAt'].'">', false);
        $page->assertSee('<input type="hidden" name="channels[text]" value="1">', false);
        $page->assertDontSee('data-mh-modal-body', false);
        $this->assertSame([], array_filter(array_slice($this->api->calls, $calls), static fn (array $call): bool => str_contains($call['path'], 'closures') || str_contains($call['path'], 'messageTransports')), 'The review asks nothing of the closures or the transports.');
    }

    public function test_lifting_sends_the_reopening_announcement_with_ends_the_key_and_the_tag_and_goes_to_the_page_lifted(): void
    {
        $this->holding(...[...self::LIFTER, PermissionKey::MessagesBroadcastView]);
        $lifted = self::closure('lifted', ['liftedAt' => self::at('+0 minutes'), 'liftedBy' => A::personSummary('chair', 'Sample Chair'), 'reopeningAnnouncementId' => A::id('reopening')]);
        $this->api->respond('POST', self::liftPath(), 200, $lifted);
        $this->api->respond('GET', self::CLOSURES.'/'.A::id('closure'), 200, $lifted);
        $this->api->respond('GET', self::EVENTS, 200, A::list([]));
        $kept = ListUrl::FIELD.'='.rawurlencode('/admin/closures');

        $this->post(self::page().'/reopening/new?'.$kept, self::lifting())->assertRedirect(self::page().'?'.$kept);
        $html = (string) $this->get(self::page())->assertOk()->getContent();

        $sent = $this->api->callsTo('POST', self::liftPath());
        $this->assertCount(1, $sent);
        $this->assertSame(['announcement' => ['title' => 'Open again', 'body' => 'The space is open.', 'endsAt' => self::sentMoment('+7 days'), 'websiteVisibility' => 'everyone', 'channels' => ['text']]], $sent[0]['body']);
        $this->assertSame([self::KEY, self::TAG], [$sent[0]['headers']['Idempotency-Key'] ?? null, $sent[0]['headers']['If-Match'] ?? null]);
        $this->assertStringContainsString('Sample Chair', $html);
        $this->assertStringContainsString('data-testid="openReopeningAnnouncement"', $html);
        $this->assertStringNotContainsString('data-testid="liftClosure"', $html, 'A lifted closure offers nothing more.');
        $this->assertStringContainsString('data-mh-notice data-testid="done">Closure lifted</div>', $html);
    }

    public function test_back_from_the_lift_review_lifts_nothing_and_draws_the_page_with_what_was_typed_the_same_key_and_the_tag(): void
    {
        $this->holding(...self::LIFTER);
        $this->api->respond('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure('declared', ['etag' => '"r3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d"']));
        $this->scriptTransports();

        $html = (string) $this->post(self::page().'/reopening/new?'.self::kept(), [...self::lifting(), ListUrl::FIELD => '/admin/closures', 'press' => 'back'])->assertOk()->getContent();

        $this->assertSame([], $this->api->callsTo('POST', self::liftPath()));
        $this->assertStringContainsString('data-testid="liftForm"', $html);
        $this->assertStringContainsString('href="'.self::page().'?'.self::kept().'" title="Back to the closure" data-testid="back"', InPlace::part($html, 'liftHead'), 'Back keeps where the closure\'s page was opened from.');
        $this->assertStringContainsString('action="'.self::page().'/reopening/review?'.self::kept().'"', $html, 'And the form, to its review.');
        $this->assertStringContainsString('name="idempotencyKey" value="'.self::KEY.'"', $html);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', $html, 'The tag the form was drawn with, not the newer one.');
        $this->assertMatchesRegularExpression('#name="endsAt"\s+value="'.self::lifting()['endsAt'].'"#', $html);
        $this->assertStringContainsString('name="channels[text]" value="1" checked', $html);
    }

    public function test_a_refusal_of_the_reopening_announcement_is_drawn_on_its_field_in_the_lift_page_with_what_was_typed(): void
    {
        $this->holding(...self::LIFTER);
        $this->api->fallback('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure());
        $this->scriptTransports();
        $this->api->respond('POST', self::liftPath(), 400, A::refusal('invalidArgument', 'Some of what was entered needs another look.', ['announcement.endsAt' => 'The end must come after now.']));

        $this->post(self::page().'/reopening/new?'.self::kept(), [...self::lifting(), ListUrl::FIELD => '/admin/closures'])->assertRedirect(self::page().'/reopening/new?'.self::kept());
        $html = (string) $this->get(self::page().'/reopening/new?'.self::kept())->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="liftRefused".*Some of what was entered needs another look\.#s', $html);
        $this->assertMatchesRegularExpression('#class="form-control is-invalid" id="liftClosure-endsAt".*The end must come after now\.#s', $html);
        $this->assertStringContainsString('data-mh-record-changed', InPlace::part($html, 'liftHead'), 'The head starts with the changes not saved.');
        $this->assertStringContainsString('name="channels[text]" value="1" checked', $html);
        $this->assertStringContainsString('name="idempotencyKey" value="'.self::KEY.'"', $html);
    }

    public function test_a_lift_over_a_change_made_since_is_drawn_in_the_page_keeping_the_tag_it_was_sent_with(): void
    {
        $this->holding(...self::LIFTER);
        $this->api->fallback('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure('declared', ['etag' => '"r3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d"']));
        $this->scriptTransports();
        $this->api->respond('POST', self::liftPath(), 412, A::refusal('changedSinceRead', self::CHANGED_SINCE));

        $this->post(self::page().'/reopening/new', self::lifting())->assertRedirect(self::page().'/reopening/new');
        $html = (string) $this->get(self::page().'/reopening/new')->assertOk()->getContent();

        $this->assertStringContainsString(self::CHANGED_SINCE, $html);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', $html, 'The form keeps the tag it was sent with.');
        $this->assertStringContainsString('value="Open again"', $html);
    }

    public function test_lifting_leads_to_the_reauthentication_for_that_closure_and_its_answer_lifts_once_with_the_same_key(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureCreate, PermissionKey::EventsClosureLift, PermissionKey::MessagesBroadcastSend, PermissionKey::MessagesAnnouncementCreate, PermissionKey::MessagesAnnouncementDelete, PermissionKey::MessagesAnnouncementEdit, PermissionKey::MessagesBroadcastCancelSend);
        $this->api->respond('POST', self::liftPath(), 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->scriptReauthentication();
        $this->api->respond('POST', self::liftPath(), 200, self::closure('lifted', ['liftedAt' => self::at('+0 minutes'), 'reopeningAnnouncementId' => A::id('reopening')]));
        $this->api->fallback('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure());
        $this->scriptTransports();
        $review = self::page().'/reopening/review?'.self::kept();

        $this->from($review)->post(self::page().'/reopening/new?'.self::kept(), [...self::lifting(), ListUrl::FIELD => '/admin/closures'])
            ->assertRedirect(self::page().'/reopening/new?'.self::kept());
        $this->get(self::page().'/reopening/new?'.self::kept())->assertOk()->assertSee('data-testid="confirmDialog"', false)->assertSee('data-testid="liftForm"', false);
        $sendTo = session(Reauthentications::DIALOG_KEY.'.sendTo');
        $this->assertSame('/admin/closures/'.A::id('closure').'/reopening/new', $sendTo, 'The dialog\'s answer goes to the bare address, as a browser sends it.');
        $this->from(self::page().'/reopening/new?'.self::kept())->post($sendTo, $this->confirmed())
            ->assertRedirect(self::page().'?'.self::kept())->assertSessionHas(AdminFeedback::DONE, 'Closure lifted');

        $reauthentication = $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body'];
        $this->assertIsArray($reauthentication);
        $this->assertSame(['liftClosure', ['closureId' => A::id('closure')]], [$reauthentication['operationId'], $reauthentication['pathParameters']]);
        $calls = $this->api->callsTo('POST', self::liftPath());
        $this->assertCount(2, $calls);
        $this->assertSame([self::KEY, self::KEY], array_map(static fn (array $call): ?string => $call['headers']['Idempotency-Key'] ?? null, $calls));
        $this->assertSame([self::TAG, self::TAG], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $calls));
        $this->assertSame($calls[0]['body'], $calls[1]['body']);
    }

    public function test_the_reauthentication_cancelled_draws_the_lift_page_with_what_was_typed_and_where_it_was_opened_from_and_lifts_nothing_more(): void
    {
        $this->holding(...self::LIFTER);
        $this->api->respond('POST', self::liftPath(), 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->scriptReauthentication();
        $this->api->fallback('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure());
        $this->scriptTransports();

        $this->from(self::page().'/reopening/review?'.self::kept())->post(self::page().'/reopening/new?'.self::kept(), [...self::lifting(), ListUrl::FIELD => '/admin/closures'])
            ->assertRedirect(self::page().'/reopening/new?'.self::kept());
        $state = session(Reauthentications::DIALOG_KEY.'.state');
        $this->assertIsString($state, 'The dialog was drawn.');
        $this->get('/confirm/cancel?state='.urlencode($state))->assertRedirect(self::page().'/reopening/new?'.self::kept());
        $html = (string) $this->get(self::page().'/reopening/new?'.self::kept())->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="confirmDialog"', $html);
        $this->assertMatchesRegularExpression('#name="body" rows="8"[^>]*>The space is open\.</textarea>#', $html, 'What was typed comes back.');
        $this->assertStringContainsString('name="channels[text]" value="1" checked', $html);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', $html, 'With the tag it was sent with.');
        $this->assertStringContainsString('name="'.IdempotencyKeys::FIELD.'" value="'.self::KEY.'"', $html, 'With the key it was sent with, so a second press lifts once.');
        $this->assertStringContainsString('data-mh-record-changed', InPlace::part($html, 'liftHead'));
        $this->assertStringContainsString('href="'.self::page().'?'.self::kept().'" title="Back to the closure" data-testid="back"', InPlace::part($html, 'liftHead'));
        $this->assertCount(1, $this->api->callsTo('POST', self::liftPath()), 'Nothing is sent again.');
    }

    public function test_a_review_posted_by_a_person_who_may_not_lift_goes_back_to_the_lift_page_with_the_kits_words_and_draws_no_review(): void
    {
        $this->holding(PermissionKey::EventsClosureView);
        $this->api->fallback('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure());
        $this->scriptTransports();

        $this->post(self::page().'/reopening/review?'.self::kept(), self::lifting())->assertRedirect(self::page().'/reopening/new?'.self::kept());
        $html = (string) $this->get(self::page().'/reopening/new?'.self::kept())->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="liftRefused".*'.preg_quote(NoPermission::WORDS, '#').'#s', $html);
        InPlace::assertDisabledIn(InPlace::part($html, 'liftHead'), 'save');
        $this->assertSame([], $this->api->callsTo('POST', self::liftPath()));
    }

    /**
     * The destination the closure's page was opened from, the list of closures, as an address's query carries it.
     */
    private static function kept(): string
    {
        return ListUrl::FIELD.'='.rawurlencode('/admin/closures');
    }
}
