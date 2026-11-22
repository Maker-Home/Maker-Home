<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Closures;

use App\ApiClient\PermissionKey;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Admin\IdempotencyKeys;
use App\Support\SignIn\TokenGrant;
use Tests\Feature\Admin\Events\EventsScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The admin's pages of closures (docs/design.md EVT-27): the menu's entry, the list, the three pages that
 * declare a closure, each carrying what the one before took as hidden fields, the call as sent, the
 * reauthentication it leads to, each refusal on the page whose field it names, a closure's page in each
 * state, and lifting. Every answer is scripted, from the test's clock, in a zone that is not UTC.
 */
final class ClosureScreensTest extends EventsScreenTestCase
{
    /** The closures at the API. */
    private const string CLOSURES = '/api/v1/closures';

    /** The events an admin lists over a span. */
    private const string EVENTS = '/api/v1/events';

    /** An idempotency key as the check draws one. */
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /** The three events of the period. */
    private const string FIRST = 'EventEventEventEvent0A';

    private const string SECOND = 'EventEventEventEvent0B';

    private const string THIRD = 'EventEventEventEvent0C';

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
            'etag' => '"r132af3a3f1d91ca1a45f98e19b755c16"',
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
     * A published event with one meeting, as listEvents answers it.
     *
     * @param  string  $id  Its id.
     * @param  string  $title  Its title.
     * @param  string  $starts  When it meets, from now.
     * @param  int  $registered  How many are registered.
     * @param  bool  $instructor  Whether it has an instructor on record.
     * @param  string  $state  Its state.
     * @return array<string, mixed>
     */
    private static function event(string $id, string $title, string $starts, int $registered, bool $instructor, string $state = 'published'): array
    {
        $at = self::at($starts);

        return self::managed(['state' => $state, 'publishedAt' => self::at('-2 days')], [
            'id' => $id,
            'title' => $title,
            'meetings' => [['id' => 'Meeting'.substr($id, -15), 'etag' => '"r032edfddce667496e570a960e310d245"', 'startsAt' => $at, 'endsAt' => self::at($starts.' +2 hours'), 'day' => substr($at, 0, 10)]],
            'registeredCount' => $registered,
            'instructors' => $instructor ? [['id' => A::id('teacher'), 'etag' => '"rbd126cc1e2af6d855089a60494b2783d"', 'name' => 'Sample Instructor', 'hasPhoto' => false]] : [],
        ]);
    }

    /**
     * The period's events, the list answers them every time: one outside the period, one draft, and
     * three published, out of order.
     */
    private function scriptPeriodEvents(): void
    {
        $this->api->fallback('GET', self::EVENTS, 200, A::list([
            self::event(self::THIRD, 'Sample event three', '+4 days', 4, false),
            self::event(self::FIRST, 'Sample event one', '+2 days', 3, true),
            self::event('EventEventEventEvent0D', 'Sample event outside', '+9 days', 1, true),
            self::event('EventEventEventEvent0E', 'Sample draft', '+3 days', 0, true, 'draft'),
            self::event(self::SECOND, 'Sample event two', '+3 days', 5, true),
        ]));
    }

    /**
     * The fields the period's page sends.
     *
     * @return array<string, string>
     */
    private static function period(): array
    {
        return ['startsAt' => self::typed(self::at('+1 day')), 'endsAt' => self::typed(self::at('+5 days')), 'reason' => 'A storm is coming.', 'announcement' => "The space is closed.\nStay safe."];
    }

    /**
     * The fields the events' page sends, with a mix of choices.
     *
     * @return array<string, mixed>
     */
    private static function chosen(): array
    {
        return [...self::period(), 'choices' => [self::FIRST => 'cancel', self::SECOND => 'askInstructor', self::THIRD => 'cancel']];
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
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, ['id' => 'AgainAgainAgainAgain02', 'etag' => '"rf91b3229d6a379be7ae68c9fc4d5ee32"', 'action' => 'Declare a closure.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('POST', '/api/v1/frontendReauthentications/AgainAgainAgainAgain02/answers', 204);
    }

    public function test_the_menu_offers_closures_to_a_person_who_may_read_them(): void
    {
        $this->holding(PermissionKey::EventsClosureView);
        $this->api->answer('GET', self::CLOSURES, 200, A::list([]));

        $page = $this->get('/admin/closures');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Closures');
    }

    public function test_the_menu_does_not_offer_closures_without_the_permission(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll);
        $this->api->answer('GET', self::EVENTS, 200, A::list([]));

        $page = $this->get('/admin/events');

        self::assertMenuOffers($page, 'Events');
        self::assertMenuDisables($page, 'Closures');
    }

    public function test_the_list_is_a_table_newest_first_with_declare_a_closure_for_who_may_declare(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureDeclare);
        $this->api->answer('GET', self::CLOSURES, 200, A::list([
            self::closure('declared', ['reason' => 'Sample reason new']),
            self::closure('lifted', ['id' => A::id('older'), 'etag' => '"r0007bd8a3023a91113bd25f407632b0c"', 'reason' => 'Sample reason old']),
        ], 'nextClosures'));

        $page = $this->get('/admin/closures');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['>From</th>', '>Until</th>', '>Reason</th>', '>Status</th>'], false);
        $page->assertSeeInOrder(['Sample reason new', 'Declared', 'Sample reason old', 'Lifted']);
        $page->assertSee('href="http://localhost/admin/closures/'.A::id('closure').'"', false)->assertSee('href="http://localhost/admin/closures/'.A::id('older').'"', false);
        $page->assertSee(self::shown(self::at('+1 day')));
        $page->assertSee('<a class="btn btn-primary" href="http://localhost/admin/closures/new" data-testid="declareClosure">Declare a closure</a>', false);
        $page->assertSee('href="http://localhost/admin/closures?cursor=nextClosures"', false);
    }

    public function test_an_empty_list_says_no_closures_and_draws_declare_disabled_for_who_may_not_declare(): void
    {
        $this->holding(PermissionKey::EventsClosureView);
        $this->api->answer('GET', self::CLOSURES, 200, A::list([]));

        $page = $this->get('/admin/closures');

        self::assertAdminPage($page);
        $page->assertSee('data-testid="noClosures"', false)->assertSee('No closures')->assertDontSee('/admin/closures/new', false)->assertDontSee('<table', false);
        self::assertControlDisabled($page, 'declareClosure');
    }

    public function test_the_pages_drawn_with_the_view_permission_alone_leave_out_no_control(): void
    {
        $this->assertControlsDisabledNotLeftOut('/admin/closures', [PermissionKey::EventsClosureView], function (): void {
            $this->api->answer('GET', self::CLOSURES, 200, A::list([self::closure()]));
        });
        $this->assertControlsDisabledNotLeftOut('/admin/closures/'.A::id('closure'), [PermissionKey::EventsClosureView], function (): void {
            $this->api->answer('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure());
            $this->api->answer('GET', self::EVENTS, 200, A::list([]));
        });
    }

    public function test_the_period_page_asks_from_until_reason_and_announcement_and_continues_to_the_events(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureDeclare);

        $page = $this->get('/admin/closures/new');

        self::assertAdminPage($page);
        $page->assertSee('action="http://localhost/admin/closures/new/events"', false);
        $page->assertSeeInOrder(['>From</label>', 'type="datetime-local"', 'name="startsAt"', '>Until</label>', 'type="datetime-local"', 'name="endsAt"', '>Reason</label>', '>Announcement</label>', '<textarea', 'Sent to every member, on the channel each chose.', '>Continue</button>'], false);
        $page->assertDontSee('data-mh-modal-body', false);
    }

    public function test_the_events_page_lists_the_periods_published_events_in_order_each_at_keep_and_carries_the_period(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureDeclare, PermissionKey::EventsEventViewAll);
        $this->scriptPeriodEvents();

        $page = $this->post('/admin/closures/new/events', self::period());

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Sample event one', self::shown(self::at('+2 days')), '>3<', 'Sample event two', '>5<', 'Sample event three', '>4<'], false);
        $page->assertDontSee('Sample event outside')->assertDontSee('Sample draft');
        $html = (string) $page->getContent();
        foreach ([self::FIRST, self::SECOND, self::THIRD] as $id) {
            $this->assertMatchesRegularExpression('#name="choices\['.$id.'\]" value="keep" checked#', $html);
        }
        foreach (self::period() as $field => $value) {
            $page->assertSee('<input type="hidden" name="'.$field.'" value="'.e($value).'">', false);
        }
        $page->assertSee('action="http://localhost/admin/closures/new/review"', false)->assertSee('>Continue</button>', false);
        $page->assertSeeInOrder(['>Keep all</button>', '>Cancel all</button>', '>Ask all instructors</button>'], false);
        $query = $this->api->callsTo('GET', self::EVENTS)[0]['query'];
        $this->assertSame([(new \DateTimeImmutable(self::at('+1 day')))->setTimezone(new \DateTimeZone(self::ZONE))->modify('-1 day')->format('Y-m-d'), (new \DateTimeImmutable(self::at('+5 days')))->setTimezone(new \DateTimeZone(self::ZONE))->format('Y-m-d')], [$query['from'], $query['until']]);
    }

    public function test_ask_the_instructor_is_not_offered_for_an_event_with_no_instructor(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureDeclare, PermissionKey::EventsEventViewAll);
        $this->scriptPeriodEvents();

        $html = (string) $this->post('/admin/closures/new/events', self::period())->getContent();

        $this->assertStringContainsString('name="choices['.self::FIRST.']" value="askInstructor"', $html);
        $this->assertStringNotContainsString('name="choices['.self::THIRD.']" value="askInstructor"', $html);
        $this->assertStringContainsString('name="choices['.self::THIRD.']" value="cancel"', $html);
    }

    public function test_the_three_buttons_set_every_row_and_ask_all_instructors_leaves_an_event_with_none_as_it_was(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureDeclare, PermissionKey::EventsEventViewAll);
        $this->scriptPeriodEvents();

        $canceled = (string) $this->post('/admin/closures/new/events', [...self::period(), 'all' => 'cancel'])->getContent();
        $asked = (string) $this->post('/admin/closures/new/events', [...self::chosen(), 'all' => 'askInstructor'])->getContent();
        $kept = (string) $this->post('/admin/closures/new/events', [...self::chosen(), 'all' => 'keep'])->getContent();

        foreach ([self::FIRST, self::SECOND, self::THIRD] as $id) {
            $this->assertMatchesRegularExpression('#name="choices\['.$id.'\]" value="cancel" checked#', $canceled);
            $this->assertMatchesRegularExpression('#name="choices\['.$id.'\]" value="keep" checked#', $kept);
        }
        $this->assertMatchesRegularExpression('#name="choices\['.self::FIRST.'\]" value="askInstructor" checked#', $asked);
        $this->assertMatchesRegularExpression('#name="choices\['.self::SECOND.'\]" value="askInstructor" checked#', $asked);
        $this->assertMatchesRegularExpression('#name="choices\['.self::THIRD.'\]" value="cancel" checked#', $asked);
    }

    public function test_the_check_counts_a_mix_of_choices_and_carries_everything_with_a_key(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureDeclare, PermissionKey::EventsEventViewAll);
        $this->scriptPeriodEvents();

        $page = $this->post('/admin/closures/new/review', self::chosen());

        self::assertAdminPage($page);
        $page->assertSee('2 events canceled, 7 registrations canceled and refunded where owed');
        $page->assertSee('The instructors of 1 event are asked to decide');
        $page->assertSee('Every member is told, on the channel each chose');
        $page->assertSeeInOrder(['The space is closed.', 'Stay safe.', '>From<', self::shown(self::sentMoment('+1 day')), '>Until<', '>Reason<', 'A storm is coming.'], false);
        $page->assertSee('action="http://localhost/admin/closures"', false)->assertSee('>Declare the closure</button>', false);
        $page->assertSee('formaction="http://localhost/admin/closures/new/events">Back</button>', false);
        foreach (self::chosen()['choices'] as $id => $choice) {
            $page->assertSee('<input type="hidden" name="choices['.$id.']" value="'.$choice.'">', false);
        }
        $page->assertSee('<input type="hidden" name="startsAt" value="'.self::period()['startsAt'].'">', false);
        $this->assertMatchesRegularExpression('#<input type="hidden" name="'.IdempotencyKeys::FIELD.'" value="[0-9a-f]{32}">#', (string) $page->getContent());
    }

    public function test_declaring_sends_the_period_the_texts_and_each_event_not_kept_with_the_key_and_the_page_says_so_once(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureDeclare);
        $this->scriptPeriodEvents();
        $this->api->answer('POST', self::CLOSURES, 201, self::closure());
        $this->api->fallback('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure());
        $send = [...self::chosen(), 'choices' => [self::FIRST => 'cancel', self::SECOND => 'keep', self::THIRD => 'cancel'], IdempotencyKeys::FIELD => self::KEY];

        $this->post('/admin/closures', $send)->assertStatus(303)->assertRedirect('http://localhost/admin/closures/'.A::id('closure'))->assertSessionHas(AdminFeedback::DONE, 'Closure declared');

        $sent = $this->api->callsTo('POST', self::CLOSURES);
        $this->assertCount(1, $sent);
        $this->assertSame([
            'startsAt' => self::sentMoment('+1 day'),
            'endsAt' => self::sentMoment('+5 days'),
            'reason' => 'A storm is coming.',
            'announcement' => ['title' => 'Closed', 'body' => "The space is closed.\nStay safe.", 'websiteVisibility' => 'everyone'],
            'events' => [['eventId' => self::FIRST, 'action' => 'cancel'], ['eventId' => self::THIRD, 'action' => 'cancel']],
        ], $sent[0]['body']);
        $this->assertSame(self::KEY, $sent[0]['headers']['Idempotency-Key']);
        $this->get('/admin/closures/'.A::id('closure'))->assertSee('Closure declared');
        $this->get('/admin/closures/'.A::id('closure'))->assertDontSee('Closure declared');
    }

    public function test_declaring_leads_to_the_reauthentication_and_its_answer_sends_the_declaration_once(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureDeclare);
        $this->scriptPeriodEvents();
        $this->api->answer('POST', self::CLOSURES, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->scriptReauthentication();
        $this->api->answer('POST', self::CLOSURES, 201, self::closure());
        $send = [...self::chosen(), IdempotencyKeys::FIELD => self::KEY];

        $this->post('/admin/closures', $send)->assertStatus(303);
        $this->post('/admin/closures', [...$send, ...$this->confirmed()])->assertRedirect('http://localhost/admin/closures/'.A::id('closure'))->assertSessionHas(AdminFeedback::DONE, 'Closure declared');

        $calls = $this->api->callsTo('POST', self::CLOSURES);
        $this->assertCount(2, $calls);
        $this->assertSame([self::KEY, self::KEY], array_map(static fn (array $call): string => $call['headers']['Idempotency-Key'], $calls));
        $reauthentication = $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body'];
        $this->assertIsArray($reauthentication);
        $this->assertSame('declareClosure', $reauthentication['operationId']);
    }

    public function test_the_check_keeps_the_key_it_sent_after_the_key_was_used_already_with_other_details(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureDeclare, PermissionKey::EventsEventViewAll);
        $this->scriptPeriodEvents();
        $this->api->answer('POST', self::CLOSURES, 409, A::refusal('idempotencyKeyReused', 'That was already sent with different details.'));

        $page = $this->post('/admin/closures', [...self::chosen(), IdempotencyKeys::FIELD => self::KEY]);

        $page->assertSee('data-testid="closureCheck"', false)->assertSee('That was already sent with different details.');
        $page->assertSee('<input type="hidden" name="'.IdempotencyKeys::FIELD.'" value="'.self::KEY.'">', false);
    }

    public function test_a_refusal_of_the_period_is_drawn_on_the_period_page_on_its_field_with_what_was_typed(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureDeclare);
        $this->scriptPeriodEvents();
        $this->api->answer('POST', self::CLOSURES, 400, A::refusal('malformed', 'Some of what was entered needs another look.', ['endsAt' => 'A closure lasts at most 366 days.']));

        $page = $this->post('/admin/closures', [...self::chosen(), IdempotencyKeys::FIELD => self::KEY]);

        self::assertAdminPage($page, 400);
        $page->assertSee('data-testid="closurePeriod"', false)->assertSee('Some of what was entered needs another look.')->assertSee('A closure lasts at most 366 days.');
        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="declareClosure-endsAt"/', (string) $page->getContent());
        $page->assertSee('value="'.self::period()['startsAt'].'"', false)->assertSee('value="A storm is coming."', false);
        $page->assertSee('<input type="hidden" name="choices['.self::SECOND.']" value="askInstructor">', false);
    }

    public function test_a_refusal_of_an_event_is_drawn_on_the_events_page_naming_the_event_by_its_title(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureDeclare, PermissionKey::EventsEventViewAll);
        $this->scriptPeriodEvents();
        $this->api->answer('POST', self::CLOSURES, 422, A::refusal('unknownReference', 'One of the events cannot be closed.', ['events.1.eventId' => 'That event has no meeting in the period.']));
        $this->api->answer('GET', self::EVENTS.'/'.self::SECOND, 200, self::event(self::SECOND, 'Sample event two', '+3 days', 5, true));

        $page = $this->post('/admin/closures', [...self::chosen(), IdempotencyKeys::FIELD => self::KEY]);

        self::assertAdminPage($page, 422);
        $page->assertSee('data-testid="closureEvents"', false)->assertSee('One of the events cannot be closed.')->assertSee('Sample event two: That event has no meeting in the period.');
        $this->assertMatchesRegularExpression('#name="choices\['.self::THIRD.'\]" value="cancel" checked#', (string) $page->getContent());
    }

    public function test_a_declared_closure_shows_its_facts_its_events_as_they_stand_and_the_lift_form(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureDeclare, PermissionKey::EventsEventViewAll);
        $this->api->answer('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure());
        $this->api->answer('GET', self::EVENTS, 200, A::list([
            self::event(self::FIRST, 'Sample event one', '+2 days', 3, true, 'canceled'),
            self::event(self::SECOND, 'Sample event two', '+3 days', 5, true),
        ]));

        $page = $this->get('/admin/closures/'.A::id('closure'));

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['>From<', self::shown(self::at('+1 day')), '>Until<', self::shown(self::at('+5 days')), '>Status<', 'Declared', '>Reason<', 'A storm is coming.', '>Declared by<', 'Sample Board Member'], false);
        $page->assertSeeInOrder(['href="http://localhost/admin/events/'.self::FIRST.'">Sample event one</a>', 'Canceled', 'href="http://localhost/admin/events/'.self::SECOND.'">Sample event two</a>', 'Published'], false);
        $page->assertSee('action="http://localhost/admin/closures/'.A::id('closure').'/reopening"', false)->assertSee('>Lift the closure</button>', false);
        $page->assertSee('Sent to every member, on the channel each chose.');
        $this->assertMatchesRegularExpression('#<input type="hidden" name="'.IdempotencyKeys::FIELD.'" value="[0-9a-f]{32}">#', (string) $page->getContent());
        $page->assertDontSee('Lifted by');
    }

    public function test_a_closure_of_200_days_reads_its_events_as_one_list_page_by_page_each_once(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsEventViewAll);
        $this->api->answer('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure(fields: ['endsAt' => self::at('+201 days')]));
        $this->api->answer('GET', self::EVENTS, 200, A::list([self::event(self::FIRST, 'Sample event one', '+2 days', 3, true)], 'nextPageOfEvents'));
        $this->api->answer('GET', self::EVENTS, 200, A::list([self::event(self::SECOND, 'Sample event two', '+150 days', 5, true)]));

        $page = $this->get('/admin/closures/'.A::id('closure'));

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        foreach ([self::FIRST, self::SECOND] as $id) {
            $this->assertSame(1, substr_count($html, 'href="http://localhost/admin/events/'.$id.'"'), 'Each event is listed once.');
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
        $this->api->fallback('GET', '/api/v1/tokens/current', 200, ['rolePowersLive' => false] + A::currentToken($this->personId, $this->sessionId, [PermissionKey::EventsClosureView->value, PermissionKey::EventsEventViewAll->value]));
        $this->api->answer('GET', '/api/v1/organization', 200, A::organization(self::ZONE));
        $this->api->answer('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure());
        $this->api->answer('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());

        $page = $this->get('/admin/closures/'.A::id('closure'));

        self::assertAdminPage($page);
        $page->assertSee('A storm is coming.')->assertSee('data-code="secondFactorNeeded"', false)->assertSee('Verify with your second factor to use this role');
        $page->assertDontSee('data-testid="noPeriodEvents"', false);
        $this->assertSame([], $this->api->callsTo('GET', self::EVENTS), 'No event is read.');
    }

    public function test_an_ended_closure_draws_lift_disabled_for_who_may_not_declare(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsEventViewAll);
        $this->api->answer('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure('ended', ['declaredBy' => null]));
        $this->api->answer('GET', self::EVENTS, 200, A::list([]));

        $page = $this->get('/admin/closures/'.A::id('closure'));

        self::assertAdminPage($page);
        $page->assertSee('data-testid="state">Ended</span>', false)->assertSee('No events in this period');
        $page->assertDontSee('Declared by')->assertDontSee('>Lift the closure</button>', false);
        self::assertControlDisabled($page, 'liftClosure');
        $this->assertMatchesRegularExpression('/<textarea [^>]*name="announcement"[^>]*disabled/', (string) $page->getContent());
    }

    public function test_a_lifted_closure_shows_when_and_by_whom_and_no_form(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureDeclare, PermissionKey::EventsEventViewAll);
        $this->api->answer('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure('lifted', [
            'liftedAt' => self::at('-10 minutes'),
            'liftedBy' => A::personSummary('chair', 'Sample Chair'),
            'reopeningAnnouncementId' => A::id('reopening'),
        ]));
        $this->api->answer('GET', self::EVENTS, 200, A::list([]));

        $page = $this->get('/admin/closures/'.A::id('closure'));

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Lifted', '>Lifted<', self::shown(self::at('-10 minutes')), '>Lifted by<', 'Sample Chair', 'No events in this period'], false);
        $page->assertDontSee('>Lift the closure</button>', false)->assertDontSee('/reopening"', false);
    }

    public function test_lifting_sends_the_announcement_with_the_key_and_the_page_says_so(): void
    {
        $this->freezeTime();
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureDeclare);
        $path = self::CLOSURES.'/'.A::id('closure').'/reopening';
        $this->api->answer('POST', $path, 200, self::closure('lifted', ['liftedAt' => self::at('+0 minutes'), 'reopeningAnnouncementId' => A::id('reopening')]));

        $this->post('/admin/closures/'.A::id('closure').'/reopening', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'announcement' => 'Open again.', IdempotencyKeys::FIELD => self::KEY])
            ->assertStatus(303)->assertRedirect('http://localhost/admin/closures/'.A::id('closure'))->assertSessionHas(AdminFeedback::DONE, 'Closure lifted');

        $sent = $this->api->callsTo('POST', $path);
        $this->assertCount(1, $sent);
        $this->assertSame(['announcement' => ['title' => 'Open again', 'body' => 'Open again.', 'endsAt' => self::at('+7 days'), 'websiteVisibility' => 'everyone']], $sent[0]['body']);
        $this->assertSame(self::KEY, $sent[0]['headers']['Idempotency-Key']);
    }

    public function test_lifting_acts_in_place_redrawing_the_closure_as_lifted(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureDeclare);
        $page = 'http://localhost/admin/closures/'.A::id('closure');
        $this->api->answer('POST', self::CLOSURES.'/'.A::id('closure').'/reopening', 200, self::closure('lifted', ['liftedAt' => self::at('+0 minutes'), 'reopeningAnnouncementId' => A::id('reopening')]));
        $this->api->answer('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure('lifted', ['liftedAt' => self::at('+0 minutes'), 'liftedBy' => A::personSummary('chair', 'Sample Chair'), 'reopeningAnnouncementId' => A::id('reopening')]));
        $this->api->answer('GET', self::EVENTS, 200, A::list([]));

        $this->call('POST', $page.'/reopening', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'announcement' => 'Open again.', IdempotencyKeys::FIELD => self::KEY], [], [], InPlace::pressed('closureBody', $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read('closureBody'))->assertOk()->getContent();

        $body = InPlace::part($html, 'closureBody');
        $this->assertStringContainsString('Sample Chair', $body);
        $this->assertStringNotContainsString('data-testid="liftForm"', $body, 'A lifted closure offers nothing more.');
        $this->assertStringContainsString('data-mh-notice data-testid="done">Closure lifted</div>', $html);
    }

    public function test_lifting_sends_the_tag_the_page_was_drawn_with_and_a_change_made_since_is_drawn_in_place_with_the_closure_as_it_stands(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureDeclare);
        $page = 'http://localhost/admin/closures/'.A::id('closure');
        $drawn = self::closure();
        $this->api->answer('GET', self::CLOSURES.'/'.A::id('closure'), 200, $drawn);
        $this->api->answer('GET', self::CLOSURES.'/'.A::id('closure'), 200, self::closure('declared', ['etag' => '"r3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d"', 'reason' => 'The storm turned.']));
        $this->api->fallback('GET', self::EVENTS, 200, A::list([]));
        $this->api->answer('POST', self::CLOSURES.'/'.A::id('closure').'/reopening', 412, A::refusal('changedSinceRead', self::CHANGED_SINCE));

        $before = InPlace::part((string) $this->get($page)->assertOk()->getContent(), 'closureBody');
        $this->call('POST', $page.'/reopening', ['etag' => $drawn['etag'], 'announcement' => 'Open again.', IdempotencyKeys::FIELD => self::KEY], [], [], InPlace::pressed('closureBody', $page))
            ->assertRedirect($page);
        $body = InPlace::part((string) $this->get($page, InPlace::read('closureBody'))->assertOk()->getContent(), 'closureBody');

        $hidden = '<input type="hidden" name="etag" value="'.e($drawn['etag']).'">';
        $this->assertStringContainsString($hidden, $before);
        $this->assertSame($drawn['etag'], $this->api->callsTo('POST', self::CLOSURES.'/'.A::id('closure').'/reopening')[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString(self::CHANGED_SINCE, $body, 'The refusal is drawn above the form that was sent.');
        $this->assertStringContainsString($hidden, $body, 'The form keeps the tag it was sent with until the closure is opened again.');
        $this->assertStringContainsString('The storm turned.', $body, 'The page is drawn from the closure as it stands.');
    }

    public function test_lifting_leads_to_the_reauthentication_for_that_closure(): void
    {
        $this->holding(PermissionKey::EventsClosureView, PermissionKey::EventsClosureDeclare);
        $path = self::CLOSURES.'/'.A::id('closure').'/reopening';
        $this->api->answer('POST', $path, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->scriptReauthentication();
        $page = 'http://localhost/admin/closures/'.A::id('closure');

        $this->from($page)->post('/admin/closures/'.A::id('closure').'/reopening', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'announcement' => 'Open again.', IdempotencyKeys::FIELD => self::KEY])->assertRedirect($page);

        $reauthentication = $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body'];
        $this->assertIsArray($reauthentication);
        $this->assertSame(['liftClosure', ['closureId' => A::id('closure')]], [$reauthentication['operationId'], $reauthentication['pathParameters']]);
    }
}
