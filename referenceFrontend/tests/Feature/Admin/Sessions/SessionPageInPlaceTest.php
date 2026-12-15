<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Sessions\ShowSession;
use App\Http\Middleware\RespondToModal;
use Dom\HTMLDocument;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\CreditAnswers;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * The presses of a session's page act in place (public/assets/parts.js): each is sent as the page's
 * script sends it, naming its parts, is answered with the page itself to go to, and that page holds each
 * part it names with the change drawn and the sentence of what was done marked as the notice. Without the
 * header the same press answers the page whole, as the other tests of the page hold.
 */
final class SessionPageInPlaceTest extends SessionsScreenTestCase
{
    /** The session's page. */
    private const string PAGE = 'http://localhost/admin/sessions/'.self::EVENT;

    public function test_publish_redraws_the_head_the_notices_and_the_form_with_its_state_and_says_so(): void
    {
        $this->signedInToManage();
        $this->scriptPage(['state' => 'published', 'publishedAt' => self::at('now')]);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/publish', 200, self::managed(['state' => 'published']));

        $this->call('POST', self::PAGE.'/publication', ['etag' => self::EVENT_TAG, 'idempotencyKey' => str_repeat('a', 32)], [], [], InPlace::pressed(ShowSession::PUBLISHED, self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PAGE);
        $html = $this->read(ShowSession::PUBLISHED);

        $parts = InPlace::parts($html, ShowSession::PUBLISHED);
        $this->assertStringNotContainsString('data-testid="publishBox"', $parts['eventHead'], 'A published session is not offered publishing again.');
        $this->assertStringContainsString('data-mh-target="'.ShowSession::SAVED.'"', $parts['eventHead'], 'Cancel names the head, the notices, the form and the people.');
        $this->assertStringContainsString('data-testid="state">Published</span>', $parts['eventHead']);
        $this->assertStringContainsString('data-testid="programFacts"', $parts['eventDetails'], 'The form is drawn again: a published session keeps its program.');
        $this->assertStringContainsString('data-mh-notice data-testid="done">Session published</div>', $html);
    }

    public function test_a_refused_cancel_opens_its_box_again_in_the_head_with_the_servers_words(): void
    {
        $this->signedInToManage();
        $this->scriptPage(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/cancel', 409, self::refused('sessionEnded', 'This session is over, so it is not canceled.'));

        $response = $this->call('POST', self::PAGE.'/cancellation', ['etag' => self::EVENT_TAG, 'idempotencyKey' => str_repeat('a', 32), 'reason' => 'Ill.'], [], [], InPlace::pressed(ShowSession::SAVED, self::PAGE));
        $response->assertRedirect(self::PAGE);
        $html = $this->read(ShowSession::SAVED);

        $head = InPlace::part($html, 'eventHead');
        $this->assertStringContainsString('data-testid="cancelBox"', $head);
        $this->assertStringContainsString('data-mh-confirm-action-opens', $head, 'The box is shown over the page again.');
        $this->assertStringContainsString('data-testid="cancelRefused"', $head);
        $this->assertStringContainsString('This session is over, so it is not canceled.', $head);
    }

    public function test_cancel_sends_the_tag_the_page_was_drawn_with_and_a_change_made_since_is_drawn_in_its_box_with_the_event_as_it_stands(): void
    {
        $this->signedInToManage();
        $published = ['state' => 'published', 'publishedAt' => self::at('-1 day')];
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['payArrangement' => self::pay(), ...$published]));
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['payArrangement' => self::pay(), ...$published, 'etag' => '"r3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d"'], ['title' => 'Renamed since']));
        $this->scriptPage($published);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/cancel', 412, self::refused('changedSinceRead', self::CHANGED_SINCE));

        $before = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'eventHead');
        $this->call('POST', self::PAGE.'/cancellation', ['etag' => self::EVENT_TAG, 'idempotencyKey' => str_repeat('a', 32), 'reason' => 'Ill.'], [], [], InPlace::pressed(ShowSession::SAVED, self::PAGE))
            ->assertRedirect(self::PAGE);
        $head = InPlace::part($this->read(ShowSession::SAVED), 'eventHead');

        $hidden = '<input type="hidden" name="etag" value="'.e(self::EVENT_TAG).'">';
        $this->assertStringContainsString($hidden, $before);
        $this->assertSame(self::EVENT_TAG, $this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/cancel')[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString(self::CHANGED_SINCE, $head, 'The refusal is drawn in the box that was pressed.');
        $this->assertStringContainsString($hidden, $head, 'The box keeps the tag it was sent with until the session is opened again.');
        $this->assertStringContainsString('Renamed since', $head, 'The page is drawn from the session as it stands.');
    }

    public function test_the_page_is_its_form_whose_save_redraws_the_head_the_notices_the_form_and_the_people(): void
    {
        $this->signedInToManage();
        $this->scriptPage(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $form = (string) HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementById(ShowSession::FORM_ID)?->getAttribute('data-mh-target');
        $this->assertSame(ShowSession::SAVED, $form, 'Save names the head, the notices, the form and the people.');
        $this->assertStringNotContainsString('data-testid="editEvent"', $html, 'The page has no Edit.');
        $this->assertMatchesRegularExpression('#<a [^>]*href="http://localhost/admin/sessions/new\?from='.self::EVENT.'"[^>]*data-testid="duplicateSession"#', $html, 'Duplicate, in More, is a plain link to the new session\'s page.');
        $this->assertDoesNotMatchRegularExpression('#<a [^>]*data-mh-modal[^>]*data-testid="duplicateSession"#', $html);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/repeat', 201, ['items' => [self::managed()]]);

        $this->call('PATCH', self::PAGE, [...self::unchangedEdit(self::managed()), 'idempotencyKey' => str_repeat('b', 32), 'repeat' => 'daily', 'recurrence' => ['count' => '2'], 'ends' => 'after'], [], [], InPlace::pressed(ShowSession::SAVED, self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PAGE);
        $read = $this->read(ShowSession::SAVED);

        InPlace::parts($read, ShowSession::SAVED);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Session saved</div>', $read);
    }

    public function test_a_registrations_cancel_redraws_the_list_the_seats_the_waiting_list_and_the_seats_held_and_never_the_form(): void
    {
        $this->signedInToManage();
        $this->scriptPage([], ['seats' => ['limit' => 10, 'left' => 7, 'status' => 'many', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]);
        $this->api->respond('POST', '/api/v1/registrations/'.A::id('first').'/cancel', 200, ['registration' => [
            'id' => A::id('first'),
            'etag' => '"r6a5ea846378ba6d5b05d2ac75466672a"', 'session' => ['id' => self::EVENT, 'etag' => '"r092605de33db1011e92f29bf1f9c0d47"', 'name' => 'Safety class one'], 'person' => A::personSummary('member', 'Sample Member'), 'registeredBy' => null, 'registeredByIntegrationKey' => null,
            'state' => 'canceled', 'priceFor' => 'member', 'price' => ['amount' => 0, 'currency' => 'USD'], 'invoiceId' => null, 'withoutCharge' => true,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT, 'canceledAt' => A::MOMENT, 'pricingLevel' => PricingLevelAnswers::summary(), 'sessionReview' => null, 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => false, 'sessionStartsAt' => '2030-01-15T09:30:00Z', 'mayCancelUntil' => '2030-01-15T09:30:00Z', 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [], 'noShow' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null,
        ], 'givenBack' => null, 'refundOrderId' => null]);

        $this->call('POST', self::PAGE.'/registrations/'.A::id('first').'/cancellation', ['etag' => self::ROW_TAG, 'reason' => '', 'idempotencyKey' => str_repeat('c', 32)], [], [], InPlace::pressed(ShowSession::REGISTRATIONS, self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PAGE);
        $html = $this->read(ShowSession::REGISTRATIONS);

        $parts = InPlace::parts($html, ShowSession::REGISTRATIONS);
        $this->assertStringContainsString('Sample Member', $parts['registrantsList']);
        $this->assertStringContainsString('data-mh-target="'.ShowSession::REGISTRATIONS.'"', $parts['registrantsList']);
        $this->assertStringContainsString('3 of 10 taken', $parts['eventSeats'], 'The seats taken, in the card Seats.');
        $this->assertArrayNotHasKey(ShowSession::FORM_PART, $parts, 'The seats are worked out, so the form is left as typed.');
        $this->assertStringContainsString('data-testid="hold"', $parts['eventHolds']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">', $html);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/registrations/'.A::id('first').'/cancel'), 'One press makes one call.');
    }

    public function test_who_is_registered_says_attendance_is_closed_to_the_instructors_once_it_is(): void
    {
        $this->signedInToManage();
        $this->scriptPage([], ['teachingClosedAt' => A::MOMENT]);

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="attendanceClosed">Attendance closed to instructors', InPlace::part($html, 'registrantsList'));
    }

    public function test_release_of_seats_held_redraws_them_with_the_seats(): void
    {
        $this->signedInToManage();
        $this->scriptPage();
        $this->api->respond('DELETE', '/api/v1/sessions/'.self::EVENT.'/purchases/'.A::id('held'), 200, self::hold('canceled'));

        $this->call('POST', self::PAGE.'/holds/'.A::id('held').'/cancellation', [], [], [], InPlace::pressed(ShowSession::HOLDS, self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PAGE);
        $html = $this->read(ShowSession::HOLDS);

        $parts = InPlace::parts($html, ShowSession::HOLDS);
        $this->assertStringContainsString('data-mh-target="'.ShowSession::HOLDS.'"', $parts['eventHolds']);
        $this->assertStringContainsString('data-testid="seatsTaken"', $parts['eventSeats']);
        $this->assertStringNotContainsString('data-testid="done"', $html);
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/sessions/'.self::EVENT.'/purchases/'.A::id('held')), 'One press makes one call.');
    }

    public function test_remove_of_an_instructor_where_the_form_draws_instructor_pay_redraws_the_form_with_them(): void
    {
        $this->signedInToManage();
        $this->scriptPage([], ['instructors' => [['id' => A::id('avery'), 'etag' => '"rc5312c879eaa508e533084fd7dc0ab1d"', 'name' => 'Avery Example', 'photoUrl' => null]]]);
        $this->api->respond('PUT', '/api/v1/sessions/'.self::EVENT.'/instructors', 200, self::managed());

        $this->call('DELETE', self::PAGE.'/instructors/'.A::id('avery'), ['etag' => self::EVENT_TAG], [], [], InPlace::pressed(ShowSession::INSTRUCTORS_AND_PAY, self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PAGE);
        $html = $this->read(ShowSession::INSTRUCTORS_AND_PAY);

        $parts = InPlace::parts($html, ShowSession::INSTRUCTORS_AND_PAY);
        $this->assertStringContainsString('data-mh-target="'.ShowSession::INSTRUCTORS_AND_PAY.'"', $parts['eventInstructors'], 'Its shares are fields of the form, so the form is drawn again, and the page asks first.');
        $this->assertStringContainsString('data-testid="instructorPayGroup"', $parts[ShowSession::FORM_PART]);
        $this->assertStringNotContainsString('data-testid="done"', $html);
    }

    public function test_add_and_remove_of_an_instructor_where_the_form_draws_no_instructor_pay_leave_the_form_alone(): void
    {
        $this->signedInToManage();
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed([], ['type' => 'event', 'program' => ['id' => 'EventProgramEventProgr01', 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open evening'], 'instructors' => [['id' => A::id('avery'), 'etag' => '"rc5312c879eaa508e533084fd7dc0ab1d"', 'name' => 'Avery Example', 'photoUrl' => null]]]));

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'eventInstructors');

        $this->assertStringContainsString('data-mh-target="'.ShowSession::INSTRUCTORS.'"', $card, 'Add and Remove name the card and the head, which takes the new tag, and never the form.');
        $this->assertStringNotContainsString(ShowSession::FORM_PART, $card);
    }

    public function test_the_presses_of_the_people_and_their_forms_keep_the_lists_address_so_a_head_drawn_again_still_steps(): void
    {
        $this->signedInToManage();
        $this->scriptPage([], ['instructors' => [['id' => A::id('avery'), 'etag' => '"rc5312c879eaa508e533084fd7dc0ab1d"', 'name' => 'Avery Example', 'photoUrl' => null]]]);
        $kept = 'from='.rawurlencode('/admin/sessions');
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/neighbors', 200, ['etag' => '"rf3bc321ade091197facebffa883f5a44"', 'previous' => null, 'next' => null, 'place' => 1, 'totalSize' => 1, 'totalSizeIsMore' => false, 'inList' => true]);

        $html = (string) $this->get(self::PAGE.'?'.$kept)->assertOk()->getContent();

        $this->assertStringContainsString(self::PAGE.'/instructors/choose?'.$kept.'"', $html, 'Add instructor keeps it.');
        $this->assertStringContainsString(self::PAGE.'/instructors/'.A::id('avery').'?'.$kept.'"', $html, 'Remove keeps it.');
        $this->assertStringContainsString(self::PAGE.'/registrations/people?'.$kept.'"', $html, 'Add a person keeps it.');
        $this->assertStringContainsString(self::PAGE.'/registrations/'.A::id('first').'/cancellation?'.$kept.'"', $html, 'Cancel registration keeps it.');
        $this->assertStringContainsString(self::PAGE.'/holds/'.A::id('held').'/cancellation?'.$kept.'"', $html, 'Release keeps it.');

        $this->api->respond('DELETE', '/api/v1/sessions/'.self::EVENT.'/purchases/'.A::id('held'), 200, self::hold('canceled'));
        $this->post(self::PAGE.'/holds/'.A::id('held').'/cancellation?'.$kept)->assertRedirect(self::PAGE.'?'.$kept);
        $this->api->respond('PUT', '/api/v1/sessions/'.self::EVENT.'/instructors', 200, self::managed());
        $this->delete(self::PAGE.'/instructors/'.A::id('avery').'?'.$kept, ['etag' => self::EVENT_TAG])->assertRedirect(self::PAGE.'?'.$kept);
    }

    public function test_cancel_redraws_the_whole_page_as_canceled_with_one_call(): void
    {
        $this->signedInToManage();
        $canceled = ['canceledAt' => self::at('now'), 'reason' => 'The instructor is ill.'];
        $this->scriptPage(['state' => 'canceled', 'publishedAt' => self::at('-1 day')], ['cancellation' => $canceled]);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/cancel', 200, self::managed(['state' => 'canceled'], ['cancellation' => $canceled]));

        $this->call('POST', self::PAGE.'/cancellation', ['etag' => self::EVENT_TAG, 'idempotencyKey' => str_repeat('a', 32), 'reason' => 'The instructor is ill.'], [], [], InPlace::pressed(ShowSession::SAVED, self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PAGE);
        $html = $this->read(ShowSession::SAVED);

        $parts = InPlace::parts($html, ShowSession::SAVED);
        $this->assertStringNotContainsString('data-testid="cancelBox"', $parts['eventHead'], 'A canceled session offers no Cancel.');
        $this->assertStringContainsString('data-testid="canceled"', $parts['eventNotices']);
        $this->assertStringNotContainsString('data-testid="done"', $html);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/cancel'), 'One press makes one call.');
    }

    public function test_after_an_unsure_refusal_the_reopened_cancel_box_alone_carries_the_kept_key(): void
    {
        $this->signedInToManage();
        $this->scriptPage(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $kept = str_repeat('e', 32);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/cancel', 503, A::refusal('unavailable', 'The system cannot answer just now. Try again in a minute.'));

        $this->call('POST', self::PAGE.'/cancellation', ['etag' => self::EVENT_TAG, 'idempotencyKey' => $kept, 'reason' => 'Ill.'], [], [], InPlace::pressed(ShowSession::SAVED, self::PAGE))->assertRedirect(self::PAGE);
        $html = $this->read(ShowSession::SAVED);

        $box = (string) HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementById('cancelSession')?->outerHTML;
        $this->assertStringContainsString('value="'.$kept.'"', $box, 'The reopened box sends the same key again.');
        $this->assertSame(1, substr_count($html, $kept), 'No other form carries it.');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/cancel'));
    }

    public function test_a_cancel_refused_where_cancel_is_no_longer_offered_is_drawn_under_the_head(): void
    {
        $this->signedInToManage();
        $this->scriptPage(['state' => 'canceled', 'publishedAt' => self::at('-1 day')], ['cancellation' => ['canceledAt' => self::at('-1 minute'), 'reason' => 'Already.']]);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/cancel', 409, self::refused('sessionEnded', 'This session is over, so it is not canceled.'));

        $this->call('POST', self::PAGE.'/cancellation', ['etag' => self::EVENT_TAG, 'idempotencyKey' => str_repeat('a', 32), 'reason' => 'Ill.'], [], [], InPlace::pressed(ShowSession::SAVED, self::PAGE))->assertRedirect(self::PAGE);
        $html = $this->read(ShowSession::SAVED);

        $this->assertMatchesRegularExpression('#data-testid="cancelRefused"><div[^>]*data-mh-notice#', $html, 'It is the page\'s notice, seen though it stands in no part the press redraws.');
        $this->assertStringContainsString('This session is over, so it is not canceled.', $html);
    }

    public function test_each_registrations_cancel_carries_a_key_of_its_own_and_its_refusal_is_drawn_in_its_row(): void
    {
        $this->signedInToManage();
        $this->scriptPage();
        $kept = str_repeat('f', 32);
        $this->api->respond('POST', '/api/v1/registrations/'.A::id('first').'/cancel', 503, A::refusal('unavailable', 'The system cannot answer just now. Try again in a minute.'));

        $this->call('POST', self::PAGE.'/registrations/'.A::id('first').'/cancellation', ['etag' => self::ROW_TAG, 'reason' => '', 'idempotencyKey' => $kept], [], [], InPlace::pressed(ShowSession::REGISTRATIONS, self::PAGE))->assertRedirect(self::PAGE);
        $document = HTMLDocument::createFromString($this->read(ShowSession::REGISTRATIONS), LIBXML_NOERROR);

        $first = (string) $document->getElementById('registrant-'.A::id('first'))?->outerHTML;
        $second = (string) $document->getElementById('registrant-'.A::id('second'))?->outerHTML;
        $this->assertStringContainsString('value="'.$kept.'"', $first, 'The refused row sends its own key again.');
        $this->assertStringContainsString('data-testid="cancelRegistrantRefused"', $first);
        $this->assertStringNotContainsString($kept, $second, 'Another row never sends that key.');
        $this->assertMatchesRegularExpression('/name="idempotencyKey" value="[0-9a-f]{32}"/', $second);
        $this->assertStringNotContainsString('data-testid="cancelRegistrantRefused"', $second);
    }

    public function test_a_person_who_may_only_view_is_drawn_the_parts_with_each_control_disabled(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionPurchaseView, PermissionKey::EventsRegistrationView, PermissionKey::EventsRosterView, PermissionKey::EventsSessionWaitlistEntryView, PermissionKey::MoneyPersonEarningView, PermissionKey::MoneyPersonPaymentView);
        $this->scriptPage();

        $html = $this->read(ShowSession::SAVED);

        $head = InPlace::part($html, 'eventHead');
        $this->assertMatchesRegularExpression('#<button[^>]*disabled[^>]*data-testid="publishBox"|<button[^>]*data-testid="publishBox"[^>]*disabled#', $head);
        $registrants = InPlace::part($html, 'registrantsList');
        $this->assertMatchesRegularExpression('#<button[^>]*disabled[^>]*data-testid="cancelRegistrant"|<button[^>]*data-testid="cancelRegistrant"[^>]*disabled#', $registrants);
        $this->assertMatchesRegularExpression('#<button[^>]*disabled[^>]*data-testid="letHoldGo"|<button[^>]*data-testid="letHoldGo"[^>]*disabled#', InPlace::part($html, 'eventHolds'));
    }

    /**
     * Sign in an admin who may manage the session, its registrations, its instructors and their pay.
     */
    private function signedInToManage(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionPurchaseView, PermissionKey::EventsRegistrationView, PermissionKey::EventsRosterView, PermissionKey::EventsSessionWaitlistEntryView, PermissionKey::EventsSessionPurchaseDelete, PermissionKey::EventsRegistrationCreate, PermissionKey::EventsRegistrationCancel,
            PermissionKey::MoneyPersonEarningView, PermissionKey::MoneyPersonPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
    }

    /**
     * Script the session's page for every read: a draft class with an arrangement of its own, two
     * registrations, one hold of seats, and nobody waiting.
     *
     * @param  array<string, mixed>  $managed  Fields of the managed answer in place of the defaults.
     * @param  array<string, mixed>  $session  Fields of its calendar part in place of the defaults.
     */
    private function scriptPage(array $managed = [], array $session = []): void
    {
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['payArrangement' => self::pay(), ...$managed], $session));
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/registrations', 200, A::list([
            ['id' => A::id('first'), 'etag' => '"r6a5ea846378ba6d5b05d2ac75466672a"', 'person' => A::personSummary('member', 'Sample Member'), 'state' => 'confirmed', 'toSign' => [], 'createdAt' => A::MOMENT, 'guestCount' => 0, 'passIssuedAt' => null, 'photoUrl' => null, 'attendance' => null, 'checkedInAt' => null, 'completedAt' => null, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [], 'noShow' => false],
            ['id' => A::id('second'), 'etag' => '"r0039dee42dad7f96e563c40455e6ab5d"', 'person' => A::personSummary('second', 'Second Person'), 'state' => 'confirmed', 'toSign' => [], 'createdAt' => A::MOMENT, 'guestCount' => 0, 'passIssuedAt' => null, 'photoUrl' => null, 'attendance' => null, 'checkedInAt' => null, 'completedAt' => null, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [], 'noShow' => false],
        ]));
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/purchases', 200, A::list([self::hold('open')]));
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/waitlistEntries', 200, A::list([]));
    }

    /**
     * The class's own instructor pay, as a session's arrangement is answered: a flat fee for the class.
     *
     * @return array<string, mixed>
     */
    private static function pay(): array
    {
        return ['type' => 'flat', 'amount' => ['amount' => 5000, 'currency' => 'USD'], 'hours' => null, 'percent' => null, 'materialsFeeCounts' => null, 'fromProgram' => false, 'shares' => [], 'sharesEqual' => true];
    }

    /**
     * The one hold of two seats, as listSessionPurchases answers it.
     *
     * @param  string  $state  Its state.
     * @return array<string, mixed>
     */
    private static function hold(string $state): array
    {
        $money = C::money(0);

        return CreditAnswers::purchase([
            'id' => A::id('held'),
            'etag' => '"r43e03c01c81df7e18a060cae72370dee"', 'type' => 'registration', 'state' => $state, 'expiresAt' => self::at('+10 minutes'),
            'subject' => ['type' => 'event', 'id' => self::EVENT, 'etag' => '"r092605de33db1011e92f29bf1f9c0d47"', 'name' => 'Sample class'], 'quantity' => 2,
            'price' => ['lines' => [], 'beforeTax' => $money, 'tax' => $money, 'total' => $money],
            'discountCodeApplied' => false, 'paymentUnderWay' => false, 'savesMethod' => false, 'checkoutUse' => 'singlePayments', 'agreements' => [], 'checkoutId' => null, 'made' => [], 'unfulfilledReason' => null, 'refund' => null,
            'createdAt' => A::MOMENT, 'completedAt' => null, 'canceledAt' => $state === 'canceled' ? A::MOMENT : null,
        ]);
    }

    /**
     * The page as the script reads it once a press is answered.
     *
     * @param  string  $target  The parts it takes.
     */
    private function read(string $target): string
    {
        return (string) $this->get(self::PAGE, InPlace::read($target))->assertOk()->getContent();
    }
}
