<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Events\ShowChangeRequest;
use App\Http\Middleware\AnswerModal;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * An instructor's request to move or cancel a class, on the admin's side (docs/design.md EVT-11, QUE-3),
 * with the client faked: the request's page for a move, side by side, and for a cancel, while it waits
 * and once it is decided; Approve, Approve anyway after a double booking, and Decline with its reason; a
 * refusal shown in the server's words; and the line on the event's page.
 */
final class ChangeRequestScreensTest extends EventsScreenTestCase
{
    /** The request every test reads. */
    private const string REQUEST = 'RequestRequestRequest01';

    /** A meeting the move asks for that the class does not have. */
    private const string NEW_START = '+9 days';

    /**
     * The request's page.
     *
     * @param  string  $under  A path under it; empty for the page.
     */
    private static function page(string $under = ''): string
    {
        return 'http://localhost/admin/events/'.self::EVENT.'/changeRequests/'.self::REQUEST.$under;
    }

    /**
     * A request as the server answers it: by default a move of the one meeting a day later and to the
     * laser lab, with a new meeting, waiting.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function request(array $fields = []): array
    {
        return [
            'id' => self::REQUEST,
            'etag' => '"rc8b565423751ef8aa523609579a16b52"', 'event' => ['id' => self::EVENT, 'etag' => '"r0e7dc872175c59391a0255649a8b2db6"', 'title' => 'Safety class one'], 'requestedBy' => A::personSummary('teacher', 'Sample Teacher'), 'type' => 'move',
            'move' => ['meetings' => [
                ['meetingId' => self::MEETING, 'startsAt' => self::at('+3 days'), 'endsAt' => self::at('+3 days +2 hours')],
                ['startsAt' => self::at(self::NEW_START), 'endsAt' => self::at(self::NEW_START.' +2 hours')],
            ], 'area' => ['id' => 'AreaAreaAreaAreaArea02', 'etag' => '"r4584f0b3e38e54543788ccca422be4f5"', 'name' => 'Laser lab']],
            'reason' => 'The wood shop is closed that day.', 'state' => 'pending', 'automatic' => false, 'createdAt' => self::at('-1 day'), ...$fields,
        ];
    }

    /**
     * Script the page's two reads: the class and the request.
     *
     * @param  array<string, mixed>  $request  The request.
     */
    private function scriptPage(array $request): void
    {
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['state' => 'published']));
        $this->api->answer('GET', '/api/v1/eventChangeRequests/'.self::REQUEST, 200, $request);
    }

    public function test_a_move_waiting_shows_its_meetings_and_area_now_and_asked_side_by_side_with_approve_and_decline(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventMarkPosted, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventChangeRequestApprove, PermissionKey::EventsEventChangeRequestDecline);
        $this->scriptPage(self::request());

        $page = $this->get(self::page());

        self::assertAdminPage($page);
        $page->assertSee('href="http://localhost/admin/events/'.self::EVENT.'" data-testid="requestClass">Safety class one</a>', false);
        $page->assertSeeTextInOrder(['Asked by', 'Sample Teacher', 'Asked', self::shown(self::at('-1 day')), 'Status', 'Pending', 'Reason', 'The wood shop is closed that day.']);
        $page->assertSeeTextInOrder(['Now', 'Asked', 'Meeting 1', self::shown(self::at('+2 days')), self::shown(self::at('+3 days')),
            'New meeting', self::shown(self::at(self::NEW_START)), 'Area', 'Area one', 'Laser lab']);
        $page->assertSee('data-testid="approve">Approve</button>', false)->assertSee('href="'.self::page('/decline').'" data-mh-modal data-mh-target="requestHead requestBody" data-testid="decline">Decline</a>', false);
        $page->assertDontSee('data-testid="approveAnyway"', false)->assertDontSee('data-testid="requestDecided"', false);
    }

    public function test_approve_and_decline_are_drawn_disabled_for_an_admin_who_may_not_decide_requests(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventChangeRequestView, PermissionKey::EventsEventChangeRequestMineView);
        $this->scriptPage(self::request());

        $page = $this->get(self::page())->assertOk();

        self::assertControlDisabled($page, 'approve');
        self::assertControlDisabled($page, 'decline');
        $page->assertDontSee('href="'.self::page('/decline').'"', false);
        $this->assertControlsDisabledNotLeftOut(self::page(), [PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventChangeRequestView], function (): void {
            $this->scriptPage(self::request());
        });
    }

    public function test_a_cancel_says_so_in_words(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventMarkPosted, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $cancel = self::request(['type' => 'cancel']);
        unset($cancel['move']);
        $this->scriptPage($cancel);

        $page = $this->get(self::page())->assertOk();

        $page->assertSee('data-testid="requestCancel"', false)->assertSeeText('Cancel the class.')->assertDontSee('data-testid="moveRow"', false);
    }

    public function test_a_declined_request_says_by_whom_and_when_with_the_admins_words_and_offers_nothing(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventMarkPosted, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->scriptPage(self::request(['etag' => '"rb35d491c03b89d481b0ff1019ebb77ad"', 'state' => 'declined', 'decidedBy' => A::personSummary('admin', 'Sample Admin'), 'decidedAt' => self::at('-2 hours'), 'declineReason' => 'The lab is booked all week.']));

        $page = $this->get(self::page())->assertOk();

        $page->assertSeeTextInOrder(['Declined', 'By Sample Admin', self::shown(self::at('-2 hours')), 'The lab is booked all week.']);
        $page->assertDontSee('data-testid="approve"', false)->assertDontSee('data-testid="decline"', false);
    }

    public function test_approve_sends_with_its_key_and_the_page_says_so_once(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventMarkPosted, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->answer('POST', '/api/v1/eventChangeRequests/'.self::REQUEST.'/approve', 200, self::request(['state' => 'approved', 'decidedBy' => A::personSummary('admin', 'Sample Admin'), 'decidedAt' => self::at('-1 minute')]));

        $this->from(self::page())->post(self::page('/approval'), ['etag' => self::ROW_TAG, 'idempotencyKey' => str_repeat('a', 32)])->assertRedirect(self::page());

        $call = $this->api->callsTo('POST', '/api/v1/eventChangeRequests/'.self::REQUEST.'/approve')[0];
        $this->assertSame([], $call['body']);
        $this->assertSame(str_repeat('a', 32), $call['headers']['Idempotency-Key'] ?? null);
        $this->scriptPage(self::request(['state' => 'approved', 'decidedBy' => A::personSummary('admin', 'Sample Admin'), 'decidedAt' => self::at('-1 minute')]));
        $this->get(self::page())->assertOk()->assertSee('data-testid="done"', false)->assertSeeText('Request approved')->assertSeeTextInOrder(['Approved', 'By Sample Admin']);
    }

    public function test_approve_and_declines_save_act_in_place_redrawing_the_head_and_the_body_as_decided(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventMarkPosted, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventChangeRequestApprove, PermissionKey::EventsEventChangeRequestDecline);
        $decided = self::request(['state' => 'approved', 'decidedBy' => A::personSummary('admin', 'Sample Admin'), 'decidedAt' => self::at('-1 minute')]);
        $this->api->answer('POST', '/api/v1/eventChangeRequests/'.self::REQUEST.'/approve', 200, $decided);
        $this->api->answer('POST', '/api/v1/eventChangeRequests/'.self::REQUEST.'/decline', 200, self::request(['state' => 'declined', 'declineReason' => 'Booked.']));

        $this->call('POST', self::page('/approval'), ['etag' => self::ROW_TAG, 'idempotencyKey' => str_repeat('a', 32)], [], [], InPlace::pressed(ShowChangeRequest::WHOLE, self::page()))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::page());
        $this->scriptPage($decided);
        $html = (string) $this->get(self::page(), InPlace::read(ShowChangeRequest::WHOLE))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowChangeRequest::WHOLE);
        $this->assertStringNotContainsString('data-testid="approveForm"', $parts['requestHead'], 'A decided request offers nothing.');
        $this->assertStringContainsString('data-testid="requestDecided"', $parts['requestBody']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Request approved</div>', $html);

        $this->call('POST', self::page('/decline'), ['etag' => self::ROW_TAG, 'idempotencyKey' => str_repeat('c', 32), 'reason' => 'Booked.'], [], [], InPlace::fromModal(self::page()))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::page());
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/eventChangeRequests/'.self::REQUEST.'/approve'), 'Approve makes one call.');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/eventChangeRequests/'.self::REQUEST.'/decline'), 'Decline makes one call.');
    }

    public function test_an_approval_that_double_books_warns_and_approve_anyway_allows_it(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventMarkPosted, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventChangeRequestApprove, PermissionKey::EventsEventChangeRequestDecline);
        $clash = 'Laser lab is held then by Open night, from 6:00 pm to 9:00 pm.';
        $this->api->answer('POST', '/api/v1/eventChangeRequests/'.self::REQUEST.'/approve', 409, self::refused('areaClash', $clash));
        $this->api->answer('POST', '/api/v1/eventChangeRequests/'.self::REQUEST.'/approve', 200, self::request(['state' => 'approved']));

        $this->from(self::page())->post(self::page('/approval'), ['etag' => self::ROW_TAG, 'idempotencyKey' => str_repeat('a', 32)])->assertRedirect(self::page());
        $this->scriptPage(self::request());
        $page = $this->get(self::page())->assertOk();

        $page->assertSee('data-testid="doubleBooking"', false)->assertSeeText($clash)->assertSee('data-testid="approveAnyway">Approve anyway</button>', false);
        $this->from(self::page())->post(self::page('/approval'), ['etag' => self::ROW_TAG, 'idempotencyKey' => str_repeat('b', 32), 'allowDoubleBooking' => '1'])->assertRedirect(self::page());
        $this->assertSame(['allowDoubleBooking' => true], $this->api->callsTo('POST', '/api/v1/eventChangeRequests/'.self::REQUEST.'/approve')[1]['body']);
    }

    public function test_a_refused_approval_is_shown_in_the_servers_words(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventMarkPosted, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->answer('POST', '/api/v1/eventChangeRequests/'.self::REQUEST.'/approve', 409, self::refused('changeRequestDecided', 'This request was decided or withdrawn already.'));

        $this->from(self::page())->post(self::page('/approval'), ['etag' => self::ROW_TAG, 'idempotencyKey' => str_repeat('a', 32)])->assertRedirect(self::page());
        $this->scriptPage(self::request());

        $this->get(self::page())->assertOk()->assertSee('data-testid="approveRefused"', false)->assertSeeText('This request was decided or withdrawn already.')->assertDontSee('data-testid="approveAnyway"', false);
    }

    public function test_approve_sends_the_tag_of_the_request_as_its_page_read_it_and_a_change_made_since_is_drawn_with_the_request_as_it_stands(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventMarkPosted, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $drawn = self::request();
        $this->scriptPage($drawn);
        $this->scriptPage([...self::request(), 'etag' => '"r3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d"', 'reason' => 'The saw is back from repair.']);
        $this->api->answer('POST', '/api/v1/eventChangeRequests/'.self::REQUEST.'/approve', 412, self::refused('changedSinceRead', self::CHANGED_SINCE));

        $before = (string) $this->get(self::page())->assertOk()->getContent();
        $this->from(self::page())->post(self::page('/approval'), ['etag' => $drawn['etag'], 'idempotencyKey' => str_repeat('a', 32)])->assertRedirect(self::page());
        $after = (string) $this->get(self::page())->assertOk()->getContent();

        $hidden = '<input type="hidden" name="etag" value="'.e($drawn['etag']).'">';
        $this->assertStringContainsString($hidden, $before);
        $this->assertSame($drawn['etag'], $this->api->callsTo('POST', '/api/v1/eventChangeRequests/'.self::REQUEST.'/approve')[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString(self::CHANGED_SINCE, $after);
        $this->assertStringContainsString($hidden, $after, 'The form keeps the tag it was sent with until the request is opened again.');
        $this->assertStringContainsString('The saw is back from repair.', $after, 'The page is drawn from the request as it stands.');
    }

    public function test_decline_asks_the_reason_and_sends_it(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventMarkPosted, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->answer('GET', '/api/v1/eventChangeRequests/'.self::REQUEST, 200, self::request());
        $this->api->answer('POST', '/api/v1/eventChangeRequests/'.self::REQUEST.'/decline', 200, self::request(['state' => 'declined', 'declineReason' => 'The lab is booked all week.']));

        $form = $this->get(self::page('/decline'));
        self::assertAdminPage($form);
        $form->assertSeeTextInOrder(['Decline the request', 'Safety class one', 'Reason', 'Decline']);

        $this->from(self::page('/decline'))->post(self::page('/decline'), ['etag' => self::ROW_TAG, 'idempotencyKey' => str_repeat('c', 32), 'reason' => 'The lab is booked all week.'])->assertRedirect(self::page());

        $call = $this->api->callsTo('POST', '/api/v1/eventChangeRequests/'.self::REQUEST.'/decline')[0];
        $this->assertSame(['reason' => 'The lab is booked all week.'], $call['body']);
        $this->assertSame(str_repeat('c', 32), $call['headers']['Idempotency-Key'] ?? null);
    }

    public function test_the_events_page_says_a_request_waits_and_leads_to_it(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['state' => 'published'], ['pendingChangeRequest' => ['id' => self::REQUEST, 'etag' => '"rc8b565423751ef8aa523609579a16b52"', 'type' => 'cancel']]));

        $page = $this->get('/admin/events/'.self::EVENT);

        self::assertAdminPage($page);
        $page->assertSee('href="'.self::page().'">An instructor asked to cancel this class.</a>', false);
    }
}
