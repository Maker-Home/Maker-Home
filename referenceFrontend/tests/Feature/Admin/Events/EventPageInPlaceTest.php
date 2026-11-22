<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Events\LetHoldGo;
use App\Http\Controllers\Admin\Events\RemoveEventInstructor;
use App\Http\Controllers\Admin\Events\ShowEvent;
use App\Http\Middleware\AnswerModal;
use Dom\HTMLDocument;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\CreditAnswers;
use Tests\Support\InPlace;

/**
 * The presses of an event's page act in place (public/assets/parts.js): each is sent as the page's
 * script sends it, naming its parts, is answered with the page itself to go to, and that page holds each
 * part it names with the change drawn and the sentence of what was done marked as the notice. Without the
 * header the same press answers the page whole, as the other tests of the page hold.
 */
final class EventPageInPlaceTest extends EventsScreenTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    /** The event's page. */
    private const string PAGE = 'http://localhost/admin/events/'.self::EVENT;

    public function test_publish_redraws_the_whole_page_with_its_state_and_says_so(): void
    {
        $this->signedInToManage();
        $this->scriptPage(['state' => 'published', 'publishedAt' => self::at('now')]);
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/publication', 200, self::managed(['state' => 'published']));

        $this->call('POST', self::PAGE.'/publication', ['etag' => self::EVENT_TAG, 'idempotencyKey' => str_repeat('a', 32)], [], [], InPlace::pressed(ShowEvent::WHOLE, self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::PAGE);
        $html = $this->read(ShowEvent::WHOLE);

        $parts = InPlace::parts($html, ShowEvent::WHOLE);
        $this->assertStringNotContainsString('data-testid="publishBox"', $parts['eventHead'], 'A published event is not offered publishing again.');
        $this->assertStringContainsString('data-mh-target="'.ShowEvent::WHOLE.'"', $parts['eventHead'], 'Cancel names the same parts.');
        $this->assertStringContainsString('data-testid="state">Published</span>', $parts['eventBody']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The event was published. It is on the calendar now.</div>', $html);
    }

    public function test_a_refused_cancel_opens_its_box_again_in_the_head_with_the_servers_words(): void
    {
        $this->signedInToManage();
        $this->scriptPage(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/cancellation', 409, self::refused('eventEnded', 'This event is over, so it is not canceled.'));

        $answer = $this->call('POST', self::PAGE.'/cancellation', ['etag' => self::EVENT_TAG, 'idempotencyKey' => str_repeat('a', 32), 'reason' => 'Ill.'], [], [], InPlace::pressed(ShowEvent::WHOLE, self::PAGE));
        $answer->assertRedirect(self::PAGE);
        $html = $this->read(ShowEvent::WHOLE);

        $head = InPlace::part($html, 'eventHead');
        $this->assertStringContainsString('data-testid="cancelBox"', $head);
        $this->assertStringContainsString('data-mh-confirm-action-opens', $head, 'The box is shown over the page again.');
        $this->assertStringContainsString('data-testid="cancelRefused"', $head);
        $this->assertStringContainsString('This event is over, so it is not canceled.', $head);
    }

    public function test_cancel_sends_the_tag_the_page_was_drawn_with_and_a_change_made_since_is_drawn_in_its_box_with_the_event_as_it_stands(): void
    {
        $this->signedInToManage();
        $published = ['state' => 'published', 'publishedAt' => self::at('-1 day')];
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['payArrangement' => self::pay(), ...$published]));
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['payArrangement' => self::pay(), ...$published, 'etag' => '"r3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d"'], ['title' => 'Renamed since']));
        $this->scriptPage($published);
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/cancellation', 412, self::refused('changedSinceRead', self::CHANGED_SINCE));

        $before = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'eventHead');
        $this->call('POST', self::PAGE.'/cancellation', ['etag' => self::EVENT_TAG, 'idempotencyKey' => str_repeat('a', 32), 'reason' => 'Ill.'], [], [], InPlace::pressed(ShowEvent::WHOLE, self::PAGE))
            ->assertRedirect(self::PAGE);
        $head = InPlace::part($this->read(ShowEvent::WHOLE), 'eventHead');

        $hidden = '<input type="hidden" name="etag" value="'.e(self::EVENT_TAG).'">';
        $this->assertStringContainsString($hidden, $before);
        $this->assertSame(self::EVENT_TAG, $this->api->callsTo('POST', '/api/v1/events/'.self::EVENT.'/cancellation')[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString(self::CHANGED_SINCE, $head, 'The refusal is drawn in the box that was pressed.');
        $this->assertStringContainsString($hidden, $head, 'The box keeps the tag it was sent with until the event is opened again.');
        $this->assertStringContainsString('Renamed since', $head, 'The page is drawn from the event as it stands.');
    }

    public function test_the_forms_of_the_head_open_in_the_modal_and_their_saves_redraw_the_whole_page(): void
    {
        $this->signedInToManage();
        $this->scriptPage(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        foreach (['setMeetings', 'editEvent'] as $opener) {
            $this->assertMatchesRegularExpression('#data-mh-modal data-mh-target="'.ShowEvent::WHOLE.'" data-testid="'.$opener.'"#', $html, $opener.' names the whole page.');
        }
        $this->assertMatchesRegularExpression('#data-mh-modal data-mh-page data-testid="duplicateEvent"#', $html, 'Duplicate saves into the new event\'s page.');
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/repeats', 201, ['items' => [self::managed()]]);

        $meeting = self::managed()['meetings'][0];
        $row = ['id' => self::MEETING, 'etag' => '"r32e036570a59b1af4e01c27c06b2f916"', 'startsAt' => self::typed($meeting['startsAt']), 'endsAt' => self::typed($meeting['endsAt']), 'shownStartsAt' => $meeting['startsAt'], 'shownEndsAt' => $meeting['endsAt']];
        $place = ['type' => 'area', 'areaId' => self::AREA, 'onlineLink' => '', 'words' => ''];
        $this->call('PUT', self::PAGE.'/meetings', ['etag' => self::EVENT_TAG, 'idempotencyKey' => str_repeat('b', 32), 'meetings' => [$row], 'place' => $place, 'drawn' => ['place' => $place], 'repeat' => 'daily', 'recurrence' => ['count' => '2'], 'ends' => 'after'], [], [], InPlace::fromModal(self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::PAGE);
        $read = $this->read(ShowEvent::WHOLE);

        InPlace::parts($read, ShowEvent::WHOLE);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Created 1 event.</div>', $read);
    }

    public function test_a_registrations_cancel_redraws_the_list_the_summary_the_waiting_list_and_the_seats_held(): void
    {
        $this->signedInToManage();
        $this->scriptPage([], ['seats' => ['limit' => 10, 'left' => 7, 'standing' => 'many', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]);
        $this->api->answer('POST', '/api/v1/eventRegistrations/'.A::id('first').'/cancellation', 200, ['registration' => [
            'id' => A::id('first'),
            'etag' => '"r6a5ea846378ba6d5b05d2ac75466672a"', 'eventId' => self::EVENT, 'eventTitle' => 'Safety class one', 'person' => A::personSummary('member', 'Sample Member'), 'registeredBy' => null, 'registeredByIntegrationKeyId' => null,
            'state' => 'canceled', 'priceFor' => 'member', 'price' => ['amount' => 0, 'currency' => 'USD'], 'invoiceId' => null, 'withoutCharge' => true,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT, 'canceledAt' => A::MOMENT, 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => false, 'eventStartsAt' => null, 'mayCancelUntil' => null, 'guestCount' => 0, 'restsOn' => [], 'heldUp' => [], 'noShow' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null,
        ], 'givenBack' => null, 'refundOrderId' => null]);

        $this->call('POST', self::PAGE.'/registrations/'.A::id('first').'/cancellation', ['etag' => self::ROW_TAG, 'reason' => '', 'idempotencyKey' => str_repeat('c', 32)], [], [], InPlace::pressed(ShowEvent::REGISTRATIONS, self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::PAGE);
        $html = $this->read(ShowEvent::REGISTRATIONS);

        $parts = InPlace::parts($html, ShowEvent::REGISTRATIONS);
        $this->assertStringContainsString('Sample Member', $parts['registrantsList']);
        $this->assertStringContainsString('data-mh-target="'.ShowEvent::REGISTRATIONS.'"', $parts['registrantsList']);
        $this->assertStringContainsString('7 left of 10', $parts['eventSummaryCard']);
        $this->assertStringContainsString('data-testid="hold"', $parts['eventHolds']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">', $html);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/eventRegistrations/'.A::id('first').'/cancellation'), 'One press makes one call.');
    }

    public function test_release_of_seats_held_redraws_them_with_the_summary(): void
    {
        $this->signedInToManage();
        $this->scriptPage();
        $this->api->answer('DELETE', '/api/v1/events/'.self::EVENT.'/purchases/'.A::id('held'), 200, self::hold('canceled'));

        $this->call('POST', self::PAGE.'/holds/'.A::id('held').'/cancellation', [], [], [], InPlace::pressed(ShowEvent::HOLDS, self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::PAGE);
        $html = $this->read(ShowEvent::HOLDS);

        $parts = InPlace::parts($html, ShowEvent::HOLDS);
        $this->assertStringContainsString('data-mh-target="'.ShowEvent::HOLDS.'"', $parts['eventHolds']);
        $this->assertStringContainsString('data-testid="seats"', $parts['eventSummaryCard']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.LetHoldGo::DONE.'</div>', $html);
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/events/'.self::EVENT.'/purchases/'.A::id('held')), 'One press makes one call.');
    }

    public function test_remove_of_an_instructor_redraws_the_instructors_with_their_pay_and_use_the_courses_redraws_the_pay(): void
    {
        $this->signedInToManage();
        $this->scriptPage([], ['instructors' => [['id' => A::id('avery'), 'etag' => '"rc5312c879eaa508e533084fd7dc0ab1d"', 'name' => 'Avery Example', 'hasPhoto' => false]]]);
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/instructors', 200, self::managed());
        $this->api->answer('DELETE', '/api/v1/events/'.self::EVENT.'/payArrangement', 200, [...self::pay(), 'fromCourse' => true]);

        $this->call('DELETE', self::PAGE.'/instructors/'.A::id('avery'), ['etag' => self::EVENT_TAG], [], [], InPlace::pressed(ShowEvent::INSTRUCTORS, self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::PAGE);
        $html = $this->read(ShowEvent::INSTRUCTORS);

        $parts = InPlace::parts($html, ShowEvent::INSTRUCTORS);
        $this->assertStringContainsString('data-mh-target="'.ShowEvent::INSTRUCTORS.'"', $parts['eventInstructors']);
        $this->assertStringContainsString('data-testid="payLine"', $parts['instructorPay']);
        $this->assertStringContainsString('data-mh-target="'.ShowEvent::PAY_SAVED.'"', $parts['instructorPay'], 'Edit and Use the course\'s name the pay with every part that carries the event\'s tag.');
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.RemoveEventInstructor::DONE.'</div>', $html);

        $this->call('DELETE', self::PAGE.'/payArrangement', ['etag' => self::TAG], [], [], InPlace::pressed(ShowEvent::PAY_SAVED, self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::PAGE);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The class uses the course&#039;s instructor pay.</div>', $this->read(ShowEvent::PAY_SAVED));
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/events/'.self::EVENT.'/payArrangement'), 'One press makes one call.');
    }

    public function test_the_save_of_the_pay_form_redraws_the_pay_in_place_with_one_call(): void
    {
        $this->signedInToManage();
        $this->scriptPage();
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/payArrangement', 200, self::pay());

        $this->call('PUT', self::PAGE.'/payArrangement', ['etag' => self::TAG, 'currency' => 'USD', 'type' => 'flat', 'flatAmount' => '50', 'per' => 'class'], [], [], InPlace::fromModal(self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::PAGE);

        $this->assertStringContainsString('data-mh-notice data-testid="done">Instructor pay saved.</div>', $this->read('instructorPay'));
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/payArrangement'));
    }

    public function test_a_pay_save_redraws_every_part_whose_form_carries_the_events_tag_so_the_next_press_sends_the_new_one(): void
    {
        $this->signedInToManage();
        $moved = '"r0000000000000000000000000000beef"';
        $taught = ['instructors' => [['id' => A::id('avery'), 'etag' => '"rc5312c879eaa508e533084fd7dc0ab1d"', 'name' => 'Avery Example', 'hasPhoto' => false]]];
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['payArrangement' => self::pay()], $taught));
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['payArrangement' => [...self::pay(), 'amount' => ['amount' => 6000, 'currency' => 'USD']], 'etag' => $moved], $taught));
        $this->scriptPage();
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/payArrangement', 200, self::pay());
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/publication', 200, self::managed(['state' => 'published']));
        $tags = static fn (string $html): array => preg_match_all('#name="etag" value="([^"]*)"#', $html, $found) > 0 ? array_values(array_unique(array_map('html_entity_decode', $found[1]))) : [];

        $page = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->call('PUT', self::PAGE.'/payArrangement', ['etag' => self::EVENT_TAG, 'currency' => 'USD', 'type' => 'flat', 'flatAmount' => '60', 'per' => 'class'], [], [], InPlace::fromModal(self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::PAGE);
        $parts = InPlace::parts($this->read(ShowEvent::PAY_SAVED), ShowEvent::PAY_SAVED);
        $this->call('POST', self::PAGE.'/publication', ['etag' => $tags($parts['eventHead'])[0] ?? '', 'idempotencyKey' => str_repeat('a', 32)], [], [], InPlace::pressed(ShowEvent::WHOLE, self::PAGE))
            ->assertNoContent();

        $this->assertStringContainsString('data-mh-target="'.ShowEvent::PAY_SAVED.'"', InPlace::part($page, 'instructorPay'), 'Edit names the pay with every part that carries the event\'s tag.');
        $this->assertSame(self::EVENT_TAG, $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/payArrangement')[0]['headers']['If-Match'] ?? null);
        $this->assertSame([$moved], $tags($parts['eventHead']), 'The head is drawn again with the tag the save moved.');
        $this->assertSame([$moved], $tags($parts['eventInstructors']));
        $this->assertSame($moved, $this->api->callsTo('POST', '/api/v1/events/'.self::EVENT.'/publication')[0]['headers']['If-Match'] ?? null, 'Publish, pressed with no reload, sends the new tag.');
    }

    public function test_cancel_redraws_the_whole_page_as_canceled_with_one_call(): void
    {
        $this->signedInToManage();
        $canceled = ['canceledAt' => self::at('now'), 'reason' => 'The instructor is ill.'];
        $this->scriptPage(['state' => 'canceled', 'publishedAt' => self::at('-1 day')], ['cancellation' => $canceled]);
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/cancellation', 200, self::managed(['state' => 'canceled'], ['cancellation' => $canceled]));

        $this->call('POST', self::PAGE.'/cancellation', ['etag' => self::EVENT_TAG, 'idempotencyKey' => str_repeat('a', 32), 'reason' => 'The instructor is ill.'], [], [], InPlace::pressed(ShowEvent::WHOLE, self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::PAGE);
        $html = $this->read(ShowEvent::WHOLE);

        $parts = InPlace::parts($html, ShowEvent::WHOLE);
        $this->assertStringNotContainsString('data-testid="cancelBox"', $parts['eventHead'], 'A canceled event offers no Cancel.');
        $this->assertStringContainsString('data-testid="canceled"', $parts['eventBody']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The event was canceled.</div>', $html);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/events/'.self::EVENT.'/cancellation'), 'One press makes one call.');
    }

    public function test_after_an_unsure_refusal_the_reopened_cancel_box_alone_carries_the_kept_key(): void
    {
        $this->signedInToManage();
        $this->scriptPage(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $kept = str_repeat('e', 32);
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/cancellation', 503, A::refusal('unavailable', 'The system cannot answer just now. Try again in a minute.'));

        $this->call('POST', self::PAGE.'/cancellation', ['etag' => self::EVENT_TAG, 'idempotencyKey' => $kept, 'reason' => 'Ill.'], [], [], InPlace::pressed(ShowEvent::WHOLE, self::PAGE))->assertRedirect(self::PAGE);
        $html = $this->read(ShowEvent::WHOLE);

        $box = (string) HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementById('cancelEvent')?->outerHTML;
        $this->assertStringContainsString('value="'.$kept.'"', $box, 'The reopened box sends the same key again.');
        $this->assertSame(1, substr_count($html, $kept), 'No other form carries it.');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/events/'.self::EVENT.'/cancellation'));
    }

    public function test_a_cancel_refused_where_cancel_is_no_longer_offered_is_drawn_under_the_head(): void
    {
        $this->signedInToManage();
        $this->scriptPage(['state' => 'canceled', 'publishedAt' => self::at('-1 day')], ['cancellation' => ['canceledAt' => self::at('-1 minute'), 'reason' => 'Already.']]);
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/cancellation', 409, self::refused('eventEnded', 'This event is over, so it is not canceled.'));

        $this->call('POST', self::PAGE.'/cancellation', ['etag' => self::EVENT_TAG, 'idempotencyKey' => str_repeat('a', 32), 'reason' => 'Ill.'], [], [], InPlace::pressed(ShowEvent::WHOLE, self::PAGE))->assertRedirect(self::PAGE);
        $body = InPlace::part($this->read(ShowEvent::WHOLE), 'eventBody');

        $this->assertStringContainsString('data-testid="cancelRefused"', $body);
        $this->assertStringContainsString('This event is over, so it is not canceled.', $body);
    }

    public function test_each_registrations_cancel_carries_a_key_of_its_own_and_its_refusal_is_drawn_in_its_row(): void
    {
        $this->signedInToManage();
        $this->scriptPage();
        $kept = str_repeat('f', 32);
        $this->api->answer('POST', '/api/v1/eventRegistrations/'.A::id('first').'/cancellation', 503, A::refusal('unavailable', 'The system cannot answer just now. Try again in a minute.'));

        $this->call('POST', self::PAGE.'/registrations/'.A::id('first').'/cancellation', ['etag' => self::ROW_TAG, 'reason' => '', 'idempotencyKey' => $kept], [], [], InPlace::pressed(ShowEvent::REGISTRATIONS, self::PAGE))->assertRedirect(self::PAGE);
        $document = HTMLDocument::createFromString($this->read(ShowEvent::REGISTRATIONS), LIBXML_NOERROR);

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
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::EventsRegistrationViewAll, PermissionKey::MoneyInstructorPayView);
        $this->scriptPage();

        $html = $this->read(ShowEvent::WHOLE.' '.ShowEvent::REGISTRATIONS);

        $head = InPlace::part($html, 'eventHead');
        $this->assertMatchesRegularExpression('#<button[^>]*disabled[^>]*data-testid="publishBox"|<button[^>]*data-testid="publishBox"[^>]*disabled#', $head);
        $registrants = InPlace::part($html, 'registrantsList');
        $this->assertMatchesRegularExpression('#<button[^>]*disabled[^>]*data-testid="cancelRegistrant"|<button[^>]*data-testid="cancelRegistrant"[^>]*disabled#', $registrants);
        $this->assertMatchesRegularExpression('#<button[^>]*disabled[^>]*data-testid="letHoldGo"|<button[^>]*data-testid="letHoldGo"[^>]*disabled#', InPlace::part($html, 'eventHolds'));
    }

    /**
     * Sign in an admin who may manage the event, its registrations and its instructors' pay.
     */
    private function signedInToManage(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::EventsEventManage, PermissionKey::EventsRegistrationViewAll, PermissionKey::EventsRegistrationManage,
            PermissionKey::MoneyInstructorPayView, PermissionKey::MoneyPayArrangementSet);
    }

    /**
     * Script the event's page for every read: a draft class with an arrangement of its own, two
     * registrations, one hold of seats, and nobody waiting.
     *
     * @param  array<string, mixed>  $managed  Fields of the managed answer in place of the defaults.
     * @param  array<string, mixed>  $event  Fields of its calendar part in place of the defaults.
     */
    private function scriptPage(array $managed = [], array $event = []): void
    {
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['payArrangement' => self::pay(), ...$managed], $event));
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT.'/registrations', 200, A::list([
            ['id' => A::id('first'), 'etag' => '"r6a5ea846378ba6d5b05d2ac75466672a"', 'person' => A::personSummary('member', 'Sample Member'), 'state' => 'confirmed', 'waiverCurrent' => true, 'waiverStillToSign' => [], 'waiverSigners' => ['person'], 'toSign' => [], 'createdAt' => A::MOMENT, 'guestCount' => 0, 'passIssuedAt' => null, 'hasPhoto' => false, 'attendance' => null, 'checkedInAt' => null, 'completedAt' => null, 'earnedCertifications' => [], 'noShowMeetingIds' => []],
            ['id' => A::id('second'), 'etag' => '"r0039dee42dad7f96e563c40455e6ab5d"', 'person' => A::personSummary('second', 'Second Person'), 'state' => 'confirmed', 'waiverCurrent' => true, 'waiverStillToSign' => [], 'waiverSigners' => ['person'], 'toSign' => [], 'createdAt' => A::MOMENT, 'guestCount' => 0, 'passIssuedAt' => null, 'hasPhoto' => false, 'attendance' => null, 'checkedInAt' => null, 'completedAt' => null, 'earnedCertifications' => [], 'noShowMeetingIds' => []],
        ]));
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT.'/purchases', 200, A::list([self::hold('open')]));
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT.'/waitlistEntries', 200, A::list([]));
    }

    /**
     * The class's own instructor pay, as an event's arrangement is answered: a flat fee for the class.
     *
     * @return array<string, mixed>
     */
    private static function pay(): array
    {
        return ['type' => 'flat', 'amount' => ['amount' => 5000, 'currency' => 'USD'], 'per' => 'class', 'hours' => null, 'percent' => null, 'materialsFeeCounts' => null, 'fromCourse' => false, 'shares' => [], 'sharesEqual' => true];
    }

    /**
     * The one hold of two seats, as listEventPurchases answers it.
     *
     * @param  string  $state  Its state.
     * @return array<string, mixed>
     */
    private static function hold(string $state): array
    {
        $money = C::money(0);

        return CreditAnswers::purchase([
            'id' => A::id('held'),
            'etag' => '"r43e03c01c81df7e18a060cae72370dee"', 'type' => 'eventRegistration', 'state' => $state, 'expiresAt' => self::at('+10 minutes'),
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
