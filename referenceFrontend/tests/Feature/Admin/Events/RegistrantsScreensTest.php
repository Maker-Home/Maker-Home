<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Events\CancelRegistrant;
use App\Http\Controllers\Admin\Events\ShowEvent;
use App\Http\Middleware\RespondToModal;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers;
use Tests\Support\CallsMade;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * Who is registered, on the admins' page of an event (docs/design.md ADM-1, EVT-7): each person with how
 * their registration stands and what they still have to sign, drawn only for an admin the API says may
 * see every registration; Add a person and Cancel offered only to one it says may manage them; finding
 * the person, the form that registers them in a modal, what it sends, and a cancel with its reason. Under
 * a row, what its registration rests on and what depends on it (CERT-5).
 */
final class RegistrantsScreensTest extends EventsScreenTestCase
{
    use CallsMade;

    public function test_an_admin_who_may_see_registrations_sees_each_with_its_state_and_what_is_left_to_sign_and_the_actions_disabled(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRosterView, PermissionKey::EventsEventWaitlistEntryView);
        $this->scriptPage();

        $page = $this->get('/admin/events/'.self::EVENT);

        self::assertAdminPage($page);
        $this->assertSame([
            'GET /api/v1/tokens/current include',
            'GET /api/v1/organization',
            'GET /api/v1/events/EventEventEventEvent01 include',
            'GET /api/v1/courses/CourseCourseCourseCo01',
            'GET /api/v1/eventCategories limit',
            'GET /api/v1/courses limit',
            'GET /api/v1/eventPublishers limit',
            'GET /api/v1/events/EventEventEventEvent01/accessRecords limit,returnTotalSize',
            'GET /api/v1/events/EventEventEventEvent01/purchases limit',
            'GET /api/v1/events/EventEventEventEvent01/checkInTablets',
            'GET /api/v1/events/EventEventEventEvent01/waitlistEntries limit',
        ], $this->callsMade(), 'The first page of the registrations comes with the event.');
        $page->assertSeeInOrder(['Who is registered', 'Guests', 'To sign', 'Sample Member', 'Registered', '2', 'data-testid="registrantToSign" data-label="To sign">Nothing</td>', 'Second Person', 'Waiting for payment', 'data-testid="registrantToSign" data-label="To sign">Liability waiver, Laser safety rules</td>', 'Gone Person', 'Canceled', 'data-testid="registrantToSign" data-label="To sign">Nothing</td>'], false);
        self::assertControlDisabled($page, 'addRegistrant');
        self::assertControlDisabled($page, 'cancelRegistrant');
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="cancelRegistrant"'), 'A canceled registration draws no cancel.');
        $page->assertDontSee('/registrations/people', false)->assertDontSee('/cancellation"', false);
        $this->assertControlsDisabledNotLeftOut('/admin/events/'.self::EVENT, [PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRosterView, PermissionKey::EventsEventWaitlistEntryView], function (): void {
            $this->scriptPage();
            $this->api->fallback('GET', '/api/v1/courses/'.self::COURSE.'/instructors', 200, A::list([['etag' => '"rb350c5b64119194441de0ba49c0900ca"', 'person' => A::personSummary('blake', 'Blake Example'), 'active' => true]]));
        });
        $this->assertSame('registrations', $this->api->callsTo('GET', '/api/v1/events/'.self::EVENT)[0]['query']['include'] ?? null, 'The first page of the registrations comes with the event.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/events/'.self::EVENT.'/registrations'), 'No list is read for the first page.');
    }

    public function test_an_admin_who_may_manage_them_is_offered_add_a_person_and_cancel_on_each_not_canceled(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRosterView, PermissionKey::EventsEventWaitlistEntryView, PermissionKey::EventsEventPurchaseDelete, PermissionKey::EventsEventRegistrationCreate, PermissionKey::EventsEventRegistrationCancel);
        $this->scriptPage();

        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();

        $this->assertStringContainsString('href="http://localhost/admin/events/'.self::EVENT.'/registrations/people" data-mh-modal data-mh-target="'.ShowEvent::REGISTRATIONS.'" data-testid="addRegistrant">Add a person</a>', $html);
        $this->assertSame(2, substr_count($html, 'data-testid="cancelRegistrant"'), 'A canceled registration offers no cancel.');
        $this->assertStringContainsString('action="http://localhost/admin/events/'.self::EVENT.'/registrations/'.A::id('first').'/cancellation"', $html);
        $this->assertMatchesRegularExpression('#id="cancelRegistrant'.A::id('first').'".*?<input type="hidden" name="etag" value="'.preg_quote(e('"r202a155f97e2597f80e930ad7854a596"'), '#').'">#s', $html, 'Cancel carries the tag of the registration\'s row of the list.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/eventRegistrations/'.A::id('first')), 'No registration is read for its tag.');
    }

    public function test_a_row_says_what_its_registration_rests_on_and_what_depends_on_it_and_a_row_without_says_nothing(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRosterView, PermissionKey::EventsEventWaitlistEntryView);
        $earlierEnds = CarbonImmutable::now('UTC')->addDays(3);
        $laterStarts = CarbonImmutable::now('UTC')->addDays(14);
        $this->scriptPage([
            'restsOn' => [['certification' => ['id' => A::id('woodShopSafety'), 'etag' => '"rb20595548054ee9c8b02a6481cc58616"', 'name' => 'Wood Shop Safety'], 'registration' => ['id' => A::id('earlier'), 'etag' => '"r6b105e6581918f22b9b923f98e62096a"', 'event' => ['id' => A::id('earlierEvent'), 'etag' => '"rd8afd441457a80ba47e2f1c7fda89282"', 'name' => 'Intro to the Wood Shop'], 'endsOn' => $earlierEnds->format('Y-m-d')]]],
            'linked' => [['id' => A::id('router'), 'etag' => '"rea7ec182b17bfceab1a8f4ae81a7ed4f"', 'event' => ['id' => A::id('routerEvent'), 'etag' => '"ra277a5ee8fe5bcf1955807307e4d8999"', 'name' => 'Router Table'], 'startsOn' => $laterStarts->format('Y-m-d'), 'link' => 'restsOnThis']],
        ]);

        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();

        $first = substr($html, (int) strpos($html, 'id="registrant-'.A::id('first').'"'));
        $first = substr($first, 0, (int) strpos($first, '</tr>'));
        $this->assertStringContainsString('data-testid="registrantRestsOn">Needs Wood Shop Safety, from a seat in Intro to the Wood Shop on '.$earlierEnds->format('l, F j').'.</span>', $first);
        $this->assertStringContainsString('data-testid="registrantDependsOnThis">The registration for Router Table on '.$laterStarts->format('l, F j').' depends on this one.</span>', $first);
        $this->assertSame(1, substr_count($html, 'data-testid="registrantRestsOn"'), 'A row that rests on nothing says nothing of it.');
        $this->assertSame(1, substr_count($html, 'data-testid="registrantDependsOnThis"'), 'A row nothing rests on says nothing of it.');
    }

    public function test_the_cancel_box_of_a_row_with_linked_registrations_warns_in_the_third_person_and_sends_the_flag(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRosterView, PermissionKey::EventsEventWaitlistEntryView, PermissionKey::EventsEventPurchaseDelete, PermissionKey::EventsEventRegistrationCreate, PermissionKey::EventsEventRegistrationCancel);
        $earlierStarts = CarbonImmutable::now('UTC')->addDays(3);
        $laterStarts = CarbonImmutable::now('UTC')->addDays(14);
        $this->scriptPage(['linked' => [
            ['id' => A::id('safety'), 'etag' => '"rea7ec182b17bfceab1a8f4ae81a7ed4f"', 'event' => ['id' => A::id('safetyEvent'), 'etag' => '"ra277a5ee8fe5bcf1955807307e4d8999"', 'name' => 'Wood Shop Safety'], 'startsOn' => $earlierStarts->format('Y-m-d'), 'link' => 'thisRestsOn'],
            ['id' => A::id('router'), 'etag' => '"rea7ec182b17bfceab1a8f4ae81a7ed4f"', 'event' => ['id' => A::id('routerEvent'), 'etag' => '"ra277a5ee8fe5bcf1955807307e4d8999"', 'name' => 'Router Table'], 'startsOn' => $laterStarts->format('Y-m-d'), 'link' => 'restsOnThis'],
        ]]);

        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();

        $first = substr($html, (int) strpos($html, 'id="registrant-'.A::id('first').'"'));
        $first = substr($first, 0, (int) strpos($first, '</tr>'));
        $this->assertInOrder($first, [
            'name="cancelLinked" value="1"',
            'Canceling this one also cancels their seat in Wood Shop Safety on '.$earlierStarts->format('l, F j').', which this class needs, and their registration for Router Table on '.$laterStarts->format('l, F j').'.',
            '>Cancel all 3</button>',
        ]);
    }

    public function test_an_admins_cancel_with_the_flag_reads_the_linked_ones_and_says_what_each_gave_back(): void
    {
        $this->holding(PermissionKey::EventsEventPurchaseDelete, PermissionKey::EventsEventRegistrationCreate);
        $id = A::id('first');
        $laterStarts = CarbonImmutable::now('UTC')->addDays(14);
        $registration = [
            'id' => $id,
            'etag' => '"r074b58100354afb8845bc8f1e0ac8b73"', 'event' => ['id' => self::EVENT, 'etag' => '"r06b730bff6c88fc7309d1e799fe9a1fe"', 'name' => 'Safety class one'], 'person' => A::personSummary('member', 'Sample Member'), 'registeredBy' => null, 'registeredByIntegrationKey' => null,
            'state' => 'canceled', 'priceFor' => 'member', 'price' => ['amount' => 2000, 'currency' => 'USD'], 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT, 'canceledAt' => A::MOMENT, 'pricingLevel' => PricingLevelAnswers::summary(), 'classReview' => null, 'cancelReason' => 'Asked by phone.', 'fullRefundUntil' => null, 'mayCancel' => false, 'eventStartsAt' => '2030-01-15T09:30:00Z', 'mayCancelUntil' => '2030-01-15T09:30:00Z', 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'noShow' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null,
        ];
        $this->api->respond('GET', '/api/v1/eventRegistrations/'.$id, 200, ['etag' => '"r1815d5a0af5f8b7c3334aa5f3302db83"', ...$registration, 'state' => 'confirmed', 'canceledAt' => null, 'cancelReason' => null, 'mayCancel' => true,
            'linked' => [['id' => A::id('router'), 'etag' => '"rea7ec182b17bfceab1a8f4ae81a7ed4f"', 'event' => ['id' => A::id('routerEvent'), 'etag' => '"ra277a5ee8fe5bcf1955807307e4d8999"', 'name' => 'Router Table'], 'startsOn' => $laterStarts->format('Y-m-d'), 'link' => 'restsOnThis']]]);
        $this->api->respond('POST', '/api/v1/eventRegistrations/'.$id.'/cancel', 200, ['registration' => ['etag' => '"r1815d5a0af5f8b7c3334aa5f3302db83"', ...$registration, 'linked' => []], 'givenBack' => ['amount' => 2000, 'currency' => 'USD'], 'refundOrderId' => A::id('refund'), 'heldAsCredit' => null, 'canceled' => [
            ['registrationId' => $id, 'eventTitle' => 'Safety class one', 'givenBack' => ['amount' => 2000, 'currency' => 'USD'], 'refundOrderId' => A::id('refund'), 'heldAsCredit' => null],
            ['registrationId' => A::id('router'), 'eventTitle' => 'Router Table', 'givenBack' => ['amount' => 3000, 'currency' => 'USD'], 'refundOrderId' => A::id('other'), 'heldAsCredit' => null],
        ]]);

        $this->post('/admin/events/'.self::EVENT.'/registrations/'.$id.'/cancellation', ['etag' => self::ROW_TAG, 'reason' => 'Asked by phone.', 'idempotencyKey' => str_repeat('ef', 16), 'cancelLinked' => '1'])
            ->assertStatus(303)->assertRedirect('http://localhost/admin/events/'.self::EVENT)
            ->assertSessionHas('admin.kept.'.CancelRegistrant::REFUNDED, ['words' => '$20.00 is refunded to the payment method used. Their registration for Router Table on '.$laterStarts->format('l, F j').' is canceled too. $30.00 is refunded to the payment method used.']);

        $this->assertSame(['reason' => 'Asked by phone.', 'cancelLinked' => true], $this->api->callsTo('POST', '/api/v1/eventRegistrations/'.$id.'/cancel')[0]['body']);
    }

    public function test_an_admins_cancel_refused_for_linked_ones_comes_back_with_the_box_open_and_the_warning(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRosterView, PermissionKey::EventsEventWaitlistEntryView, PermissionKey::EventsEventPurchaseDelete, PermissionKey::EventsEventRegistrationCreate, PermissionKey::EventsEventRegistrationCancel);
        $id = A::id('first');
        $laterStarts = CarbonImmutable::now('UTC')->addDays(14);
        $refusal = A::refusal('cancelsLinked', 'Their registration for Router Table is linked to this one and would be canceled with it. Confirm to cancel both.');
        // A refusal names a linked registration as a summary, without the tag the registration's read gives it.
        $linkedId = A::id('router');
        $refusal['error']['linked'] = [['id' => $linkedId, 'eventId' => A::id('routerEvent'), 'eventTitle' => 'Router Table', 'startsOn' => $laterStarts->format('Y-m-d'), 'link' => 'restsOnThis']];
        $this->api->respond('POST', '/api/v1/eventRegistrations/'.$id.'/cancel', 409, $refusal);

        $this->post('/admin/events/'.self::EVENT.'/registrations/'.$id.'/cancellation', ['etag' => self::ROW_TAG, 'reason' => '', 'idempotencyKey' => str_repeat('ab', 16)])->assertStatus(303)->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $this->scriptPage();
        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<details[^>]*id="cancelRegistrant'.$id.'"[^>]*\bopen\b#', $html, 'The box is drawn open.');
        $this->assertInOrder($html, ['name="cancelLinked" value="1"', 'Canceling this one also cancels their registration for Router Table on '.$laterStarts->format('l, F j').'.', '>Cancel both</button>']);
    }

    public function test_a_registration_made_with_an_event_walk_in_code_says_who_let_them_in_and_others_say_nothing(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRosterView, PermissionKey::EventsEventWaitlistEntryView);
        $this->scriptPage(['walkInBy' => A::personSummary('instructor', 'Sample Instructor')]);

        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();

        $first = substr($html, (int) strpos($html, 'id="registrant-'.A::id('first').'"'));
        $first = substr($first, 0, (int) strpos($first, '</tr>'));
        $this->assertStringContainsString('data-testid="registrantWalkIn">Walk-in. Let in by Sample Instructor.</span>', $first);
        $this->assertSame(1, substr_count($html, 'data-testid="registrantWalkIn"'), 'A registration made without a code says nothing of it.');
    }

    public function test_a_canceled_registration_whose_money_is_not_refunded_yet_says_so_linked_to_its_payment_for_a_reader_of_payments(): void
    {
        $owed = ['state' => 'canceled', 'money' => ['refundOwed' => ['amount' => 2500, 'currency' => 'USD'], 'paymentId' => A::id('payment')]];
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRosterView, PermissionKey::EventsEventWaitlistEntryView, PermissionKey::MoneyPaymentView, PermissionKey::MoneyChargeView, PermissionKey::MoneyRefundOrderView);
        $this->scriptPage($owed);

        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="registrantRefundOwed"><a href="http://localhost/admin/payments/'.A::id('payment').'">$25.00 not refunded yet</a></span>', $html);
        $this->assertSame(1, substr_count($html, 'data-testid="registrantRefundOwed"'), 'A canceled registration with nothing owed back says nothing of it.');
    }

    public function test_the_line_of_money_not_refunded_yet_leads_nowhere_for_an_admin_who_may_not_read_payments(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRosterView, PermissionKey::EventsEventWaitlistEntryView);
        $this->scriptPage(['state' => 'canceled', 'money' => ['refundOwed' => ['amount' => 2500, 'currency' => 'USD'], 'paymentId' => A::id('payment')]]);

        $plain = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="registrantRefundOwed">$25.00 not refunded yet</span>', $plain, 'Not linked for an admin who may not read payments.');
    }

    public function test_an_admin_who_may_not_see_registrations_sees_no_list_and_nothing_is_asked(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());

        $this->get('/admin/events/'.self::EVENT)->assertOk()->assertDontSee('Who is registered');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/events/'.self::EVENT.'/registrations'));
    }

    public function test_finding_a_person_leads_to_the_form_in_a_modal_which_sends_the_reason_and_the_charge(): void
    {
        $this->holding(PermissionKey::EventsEventPurchaseDelete, PermissionKey::EventsEventRegistrationCreate);
        $this->api->respond('GET', '/api/v1/people', 200, A::list([A::person('found', 'Found Person')]));

        $found = $this->get('/admin/events/'.self::EVENT.'/registrations/people?search=Found')->assertOk();
        $found->assertSee('href="http://localhost/admin/events/'.self::EVENT.'/registrations/new/'.A::id('found').'" data-mh-modal', false);

        $this->api->respond('GET', '/api/v1/people/'.A::id('found'), 200, A::person('found', 'Found Person'));
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, CalendarAnswers::given(CalendarAnswers::event('event', 'Open night', new \DateTimeImmutable('+10 days'))));
        $form = (string) $this->get('/admin/events/'.self::EVENT.'/registrations/new/'.A::id('found'))->assertOk()->getContent();
        $this->assertStringContainsString('data-mh-modal-body', $form);
        $this->assertStringContainsString('Register Found Person for this event.', $form);
        $this->assertMatchesRegularExpression('#name="idempotencyKey" value="([0-9a-f]{32})"#', $form);

        $this->api->respond('POST', '/api/v1/events/'.self::EVENT.'/registrations', 201, ['registrations' => [], 'charge' => null]);
        $this->post('/admin/events/'.self::EVENT.'/registrations/'.A::id('found'), ['reason' => 'Teaches it next time.', 'charge' => 'invoice', 'idempotencyKey' => str_repeat('ab', 16)])
            ->assertStatus(303)->assertRedirect('http://localhost/admin/events/'.self::EVENT)->assertSessionMissing('admin.done');
        $call = $this->api->callsTo('POST', '/api/v1/events/'.self::EVENT.'/registrations')[0];
        $this->assertSame(['personId' => A::id('found'), 'reason' => 'Teaches it next time.', 'withoutCharge' => false], $call['body']);
        $this->assertSame(str_repeat('ab', 16), $call['headers']['Idempotency-Key']);
    }

    public function test_add_a_person_opens_its_search_in_a_modal_and_a_person_registered_there_redraws_who_is_registered(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRosterView, PermissionKey::EventsEventWaitlistEntryView, PermissionKey::EventsEventPurchaseDelete, PermissionKey::EventsEventRegistrationCreate, PermissionKey::EventsEventRegistrationCancel);
        $page = 'http://localhost/admin/events/'.self::EVENT;
        $this->api->respond('GET', '/api/v1/people', 200, A::list([A::person('found', 'Found Person')]));
        $this->api->respond('POST', '/api/v1/events/'.self::EVENT.'/registrations', 201, ['registrations' => [], 'charge' => null]);
        $this->scriptPage(['person' => A::personSummary('found', 'Found Person')]);

        $search = $this->get('/admin/events/'.self::EVENT.'/registrations/people?search=Found', InPlace::fromModal($page))->assertOk();
        $this->call('POST', $page.'/registrations/'.A::id('found'), ['reason' => 'Teaches it next time.', 'charge' => 'invoice', 'idempotencyKey' => str_repeat('cd', 16)], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowEvent::REGISTRATIONS))->assertOk()->getContent();

        $search->assertSee('data-mh-modal-body data-mh-modal-stays', false)->assertSee('data-mh-modal data-mh-page data-mh-combobox-act data-testid="registerPerson"', false);
        $this->assertStringContainsString('Found Person', InPlace::part($html, 'registrantsList'));
        $this->assertStringNotContainsString('data-testid="done"', $html);
    }

    public function test_the_form_names_the_certifications_the_class_requires_that_the_person_does_not_hold(): void
    {
        $this->formRequiring([]);

        $form = $this->get('/admin/events/'.self::EVENT.'/registrations/new/'.A::id('found'))->assertOk();

        $form->assertSee('<p class="form-hint mt-2 mb-0" data-testid="addRegistrationRequired">Requires: Laser engraver safety, Shop safety.</p>', false);
        $form->assertSee('<p class="text-warning mt-2 mb-0" data-testid="addRegistrationLacking">Does not hold: Laser engraver safety.</p>', false);
    }

    public function test_an_admin_whose_view_of_holdings_is_limited_is_told_what_the_class_requires_and_not_what_the_person_lacks(): void
    {
        $this->formRequiring([['type' => 'area', 'recordId' => A::id('shop')]]);

        $form = $this->get('/admin/events/'.self::EVENT.'/registrations/new/'.A::id('found'))->assertOk();

        $form->assertSee('data-testid="addRegistrationRequired">Requires: Laser engraver safety, Shop safety.</p>', false);
        $form->assertDontSee('addRegistrationLacking');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.A::id('found').'/certificationHoldings'), 'A limited view is not read as whole.');
    }

    public function test_a_refused_registering_goes_back_to_the_form_with_the_servers_words(): void
    {
        $this->holding(PermissionKey::EventsEventPurchaseDelete, PermissionKey::EventsEventRegistrationCreate);
        $this->api->respond('POST', '/api/v1/events/'.self::EVENT.'/registrations', 422, A::refusal('ageLineExcludes', 'This event is for ages 16 and up, and Found Person is younger.'));

        $this->post('/admin/events/'.self::EVENT.'/registrations/'.A::id('found'), ['reason' => 'Why not.', 'idempotencyKey' => str_repeat('cd', 16)])
            ->assertStatus(303)->assertRedirect('http://localhost/admin/events/'.self::EVENT.'/registrations/new/'.A::id('found'));

        $body = $this->api->callsTo('POST', '/api/v1/events/'.self::EVENT.'/registrations')[0]['body'];
        $this->assertTrue(is_array($body) && $body['withoutCharge'] === true, 'At no charge where nothing else is chosen.');
        $this->api->respond('GET', '/api/v1/people/'.A::id('found'), 200, A::person('found', 'Found Person'));
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, CalendarAnswers::given(CalendarAnswers::event('event', 'Open night', new \DateTimeImmutable('+10 days'))));
        $this->get('/admin/events/'.self::EVENT.'/registrations/new/'.A::id('found'))->assertOk()->assertSee('Found Person is younger.')->assertSee('Why not.');
    }

    public function test_an_admin_cancels_with_a_reason_and_is_told_what_was_given_back(): void
    {
        $this->holding(PermissionKey::EventsEventPurchaseDelete, PermissionKey::EventsEventRegistrationCreate);
        $id = A::id('first');
        $this->api->respond('POST', '/api/v1/eventRegistrations/'.$id.'/cancel', 200, ['registration' => [
            'id' => $id,
            'etag' => '"r074b58100354afb8845bc8f1e0ac8b73"', 'event' => ['id' => self::EVENT, 'etag' => '"r06b730bff6c88fc7309d1e799fe9a1fe"', 'name' => 'Safety class one'], 'person' => A::personSummary('member', 'Sample Member'), 'registeredBy' => null, 'registeredByIntegrationKey' => null,
            'state' => 'canceled', 'priceFor' => 'member', 'price' => ['amount' => 2000, 'currency' => 'USD'], 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT, 'canceledAt' => A::MOMENT, 'pricingLevel' => PricingLevelAnswers::summary(), 'classReview' => null, 'cancelReason' => 'Asked by phone.', 'fullRefundUntil' => null, 'mayCancel' => false, 'eventStartsAt' => '2030-01-15T09:30:00Z', 'mayCancelUntil' => '2030-01-15T09:30:00Z', 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [], 'noShow' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null,
        ], 'givenBack' => ['amount' => 2000, 'currency' => 'USD'], 'refundOrderId' => A::id('refund')]);

        $this->post('/admin/events/'.self::EVENT.'/registrations/'.$id.'/cancellation', ['etag' => self::ROW_TAG, 'reason' => 'Asked by phone.', 'idempotencyKey' => str_repeat('ef', 16)])
            ->assertStatus(303)->assertRedirect('http://localhost/admin/events/'.self::EVENT)
            ->assertSessionHas('admin.done', 'Registration refunded');
        $this->assertStringEndsWith(' is refunded to the payment method used.', (string) (session('admin.kept.'.CancelRegistrant::REFUNDED)['words'] ?? ''), 'The list drawn again says what is refunded and how.');

        $this->assertSame(['reason' => 'Asked by phone.'], $this->api->callsTo('POST', '/api/v1/eventRegistrations/'.$id.'/cancel')[0]['body']);
    }

    /**
     * Script the event's page: a published event, and three registrations.
     *
     * @param  array<string, mixed>  $first  Fields of the first registration in place of its defaults.
     */
    private function scriptPage(array $first = []): void
    {
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]));
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT.'/registrations', 200, A::list([
            ['id' => A::id('first'), 'etag' => '"r202a155f97e2597f80e930ad7854a596"', 'person' => A::personSummary('member', 'Sample Member'), 'state' => 'confirmed', 'toSign' => [], 'createdAt' => A::MOMENT, 'guestCount' => 2, 'passIssuedAt' => null, 'photoUrl' => ContractAnswers::PHOTO_URL, 'attendance' => null, 'checkedInAt' => null, 'completedAt' => null, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [], 'noShow' => false, ...$first],
            ['id' => A::id('second'), 'etag' => '"rdc32e1c3f29ab33d85a69bb8de768065"', 'person' => A::personSummary('second', 'Second Person'), 'state' => 'awaitingPayment', 'toSign' => [['documentId' => A::id('liabilityWaiver'), 'title' => 'Liability waiver', 'stillToSign' => ['person'], 'signers' => ['person']], ['documentId' => A::id('laserRules'), 'title' => 'Laser safety rules', 'stillToSign' => ['person'], 'signers' => ['person']]], 'createdAt' => A::MOMENT, 'guestCount' => 0, 'passIssuedAt' => null, 'photoUrl' => null, 'attendance' => null, 'checkedInAt' => null, 'completedAt' => null, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [], 'noShow' => false],
            ['id' => A::id('third'), 'etag' => '"rf70ec38e416a6311d8827699cecea13b"', 'person' => A::personSummary('gone', 'Gone Person'), 'state' => 'canceled', 'toSign' => [], 'createdAt' => A::MOMENT, 'guestCount' => 0, 'passIssuedAt' => null, 'photoUrl' => null, 'attendance' => null, 'checkedInAt' => null, 'completedAt' => null, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [], 'noShow' => false],
        ]));
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT.'/purchases', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT.'/waitlistEntries', 200, A::list([]));
    }

    /**
     * The form of a class that requires two certifications, a person found who holds one current and one
     * expired, and an admin who may see holdings within some limits.
     *
     * @param  list<array{type: string, recordId: string}>  $limitedTo  What the admin's view of holdings is limited to; empty for none.
     */
    private function formRequiring(array $limitedTo): void
    {
        $this->holding(PermissionKey::EventsEventPurchaseDelete, PermissionKey::EventsEventRegistrationCreate, PermissionKey::CertificationsCertificationHoldingView, PermissionKey::CertificationsCertificationHoldingMineView);
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/permissions', 200, A::list([
            A::personPermission(PermissionKey::EventsEventRegistrationCreate->value),
            ['etag' => '"r470353957d702539e4458c37f575072a"', ...A::personPermission(PermissionKey::CertificationsCertificationHoldingView->value), 'limitedTo' => $limitedTo],
        ]));
        $this->api->respond('GET', '/api/v1/people/'.A::id('found'), 200, A::person('found', 'Found Person'));
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, CalendarAnswers::given(CalendarAnswers::event('event', 'Laser class', new \DateTimeImmutable('+10 days'), [
            'requiredCertifications' => [['id' => A::id('laser'), 'etag' => '"r6e2b45c009e2c915fb4d85c4dcdebcf7"', 'name' => 'Laser engraver safety'], ['id' => A::id('shop'), 'etag' => '"r027109aeb4efefa1fa545dccdb3306ed"', 'name' => 'Shop safety']],
        ])));
        $this->api->respond('GET', '/api/v1/people/'.A::id('found').'/certificationHoldings', 200, A::list([self::certificationHolding('shop', 'Shop safety', 'current'), self::certificationHolding('laser', 'Laser engraver safety', 'expired')]));
    }

    /**
     * A holding of the person found as the API answers it, by the certification's word.
     *
     * @param  string  $word  The word of the certification's id.
     * @param  string  $name  The certification's name.
     * @param  string  $state  Where it stands.
     * @return array<string, mixed>
     */
    private static function certificationHolding(string $word, string $name, string $state): array
    {
        $started = (new \DateTimeImmutable('-1 year'))->format('Y-m-d');

        return [
            'id' => A::id($word.'Holding'),
            'etag' => '"r405d381b6fe81f99b4985d7532e35df1"', 'person' => ['id' => A::id('found'), 'etag' => '"r169a221efe9ae9c18f9ae817019ef2dd"', 'name' => 'Found Person'], 'certification' => ['id' => A::id($word), 'etag' => '"r2a111558af540f9851233d58ce9e15a9"', 'name' => $name],
            'state' => $state, 'validFrom' => $started, 'validUntil' => null, 'renewableFrom' => null, 'renewableUntil' => null,
            'documents' => [], 'lastGrant' => ['id' => A::id($word.'Grant'), 'etag' => '"rc40a16b20a797e4b57689a6c54d0078e"', 'method' => 'hand', 'grantedBy' => null, 'note' => null, 'grantedAt' => A::MOMENT, 'periodStartsOn' => $started, 'sourceEvent' => null, 'unmetRequirements' => null],
            'refresher' => null, 'revocation' => null, 'neededBy' => [], 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ];
    }

    /**
     * That some parts stand in a page in the order given.
     *
     * @param  string  $html  The page, or the part of it.
     * @param  list<string>  $parts  The parts, in order.
     */
    private function assertInOrder(string $html, array $parts): void
    {
        $at = 0;
        foreach ($parts as $part) {
            $found = strpos($html, $part, $at);
            $this->assertNotFalse($found, 'In order: '.$part);
            $at = $found + strlen($part);
        }
    }
}
