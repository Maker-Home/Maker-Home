<?php

declare(strict_types=1);

namespace Tests\Feature\PublicSessions;

use App\Http\Controllers\Public\Sessions\HeldPurchases;
use App\Http\Controllers\Public\Sessions\MemberSide;
use App\Http\Controllers\Public\Sessions\SessionPanel;
use App\Http\Controllers\Public\Sessions\ShowSession;
use App\Http\Controllers\Public\Sessions\WaitlistWords;
use App\Http\Middleware\RespondToModal;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\CreditAnswers;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * A session's waiting list on its panel (docs/design.md EVT-6, EVT-31, W-43), drawn from what the server
 * answers: for a member who may join a full class, one waiting, one offered a seat, one waiting where
 * everyone is told and a seat is open, one not waiting there, and one the server keeps out for another
 * reason; for a visitor, the email address the place's messages go to. Joining, leaving and taking the
 * seat, each with its call and back to the session, and a refusal drawn in the server's words. On the
 * session's own page joining and leaving act in place, redrawing the side and the facts with what was done
 * as the notice; taking the seat registers, and is a page of its own.
 */
final class WaitlistTest extends PortalTestCase
{
    /** A purchase's secret, as the server shows it once. */
    private const string SECRET = 'aWaitlistPurchaseSecretOfAtLeastOneHundredTwentyEight';

    /** The session's id. */
    private string $sessionId;

    /** The place's id. */
    private string $entryId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->sessionId = A::id('event');
        $this->entryId = A::id('entry');
    }

    public function test_a_member_who_may_join_a_full_class_reads_that_it_is_full_and_joins_without_paying(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(self::full(), self::yours(false, 'sessionFull', 'This session is full.'));

        $side = $this->side();

        $this->assertInOrder($side, ['This class is full.', 'action="http://localhost/sessions/'.$this->sessionId.'/waitlist-entries"', 'name="idempotencyKey"', '>'.WaitlistWords::JOIN.'</button>']);
        $this->assertStringNotContainsString('This session is full.', $side, 'The panel says it once, as the class it is.');
        $this->assertStringNotContainsString(WaitlistWords::LEAVE, $side);
    }

    public function test_a_member_waiting_reads_their_place_how_a_seat_is_given_out_and_may_leave(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(self::full(), [...self::yours(false, 'sessionFull', 'This session is full.'), 'waitlistEntry' => $this->entry('waiting', 2)]);

        $page = (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent();
        $side = self::part($page, 'eventRegisterMember');

        $this->assertStringContainsString(SessionPanel::WAITLIST_IN_TURN, self::part($page, 'eventWaitlist'));
        $this->assertInOrder($side, ['You are 2nd on the waiting list.', 'btn-outline-secondary', WaitlistWords::LEAVE, 'name="_method" value="DELETE"']);
        $this->assertStringContainsString('action="http://localhost/sessions/'.$this->sessionId.'/waitlist-entries/'.$this->entryId.'"', $side);
        $this->assertStringNotContainsString(WaitlistWords::JOIN, $side);
        $this->assertStringNotContainsString(WaitlistWords::TAKE, $side);
    }

    public function test_a_member_offered_a_seat_reads_until_when_and_may_take_it_or_leave(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(self::full(), [...self::yours(false, 'sessionFull', 'This session is full.'), 'waitlistEntry' => $this->entry('offered', 1, CarbonImmutable::now('UTC')->addMinutes(30))]);

        $page = (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent();
        $side = self::part($page, 'eventRegisterMember');

        $this->assertInOrder($side, ['A seat is offered to you until ', 'action="http://localhost/sessions/'.$this->sessionId.'/waitlist-entries/'.$this->entryId.'/purchases"', '>'.WaitlistWords::TAKE.'</button>', WaitlistWords::LEAVE]);
        $this->assertStringNotContainsString('data-testid="eventWaitlist"', $page, 'The side says it; the line of how a seat is given out is not drawn.');
    }

    public function test_where_everyone_is_told_a_member_waiting_reads_that_the_seat_is_open_and_registers_as_usual(): void
    {
        $this->signInAsMember();
        $until = CarbonImmutable::now('UTC')->addMinutes(20)->format(C::MOMENT);
        $this->scriptEvent(['waitlistMode' => 'everyone', 'seats' => ['limit' => 8, 'left' => 1, 'status' => 'few', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => $until]],
            [...self::yours(true), 'waitlistEntry' => $this->entry('waiting', 3)]);

        $side = $this->side();

        $this->assertInOrder($side, [WaitlistWords::OPEN, 'action="http://localhost/sessions/'.$this->sessionId.'/registrations"', '>Register</button>', WaitlistWords::LEAVE]);
    }

    public function test_where_everyone_is_told_a_member_not_waiting_reads_that_the_seat_is_for_the_waiting_list(): void
    {
        $this->signInAsMember();
        $until = CarbonImmutable::now('UTC')->addMinutes(20)->format(C::MOMENT);
        $this->scriptEvent(['waitlistMode' => 'everyone', 'seats' => ['limit' => 8, 'left' => 1, 'status' => 'few', 'waitlistOpen' => true, 'reservedForWaitlistUntil' => $until]],
            self::yours(false, 'sessionFull', 'A seat is open for the waiting list until 3:30 pm.'));

        $page = (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent();
        $side = self::part($page, 'eventRegisterMember');

        $this->assertStringContainsString('A seat is open for the waiting list until ', self::part($page, 'eventWaitlist'));
        $this->assertStringNotContainsString('is full.', $side);
        $this->assertStringNotContainsString('>Register</button>', $side);
        $this->assertStringContainsString('data-mh-target="'.ShowSession::WAITLIST.'" data-testid="eventJoinWaitlist"', $side, 'Join names the same parts.');
    }

    public function test_a_member_without_the_certification_reads_why_under_register_drawn_disabled(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(self::full(), self::yours(false, 'certificationRequired', 'Wood Shop Safety is required before registering for this class. Your seat in Wood Shop Safety on Saturday, March 21 ends after this class starts, so it does not count.'));

        $side = $this->side();

        $this->assertMatchesRegularExpression('#<button[^>]*disabled[^>]*>\s*Register\s*</button>#', $side, 'Register is drawn disabled.');
        $this->assertStringContainsString('ends after this class starts, so it does not count.', $side);
        $this->assertStringNotContainsString(WaitlistWords::JOIN, $side);
    }

    public function test_a_visitor_types_the_email_address_twice_and_joins_and_the_side_says_so(): void
    {
        $this->scriptEvent(self::full(), null);
        $side = self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventRegisterNonmember');
        $this->assertInOrder($side, ['This class is full.', 'action="http://localhost/sessions/'.$this->sessionId.'/waitlist-entries"', 'name="email"', 'name="emailConfirmation"', '>'.WaitlistWords::JOIN.'</button>']);
        $this->assertStringNotContainsString('name="name"', $side, 'Nothing is asked but the address.');
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/waitlistEntries', 201, ['id' => $this->entryId, 'etag' => '"r35551bcd9f63dcd5555a6e1206bd86dd"', 'session' => ['id' => $this->sessionId, 'etag' => '"r122b5548cd79eff0f9b33b088563d13f"', 'name' => 'Sample class'], 'quantity' => 1, 'state' => 'waiting']);

        $this->post($this->path().'/waitlist-entries', ['idempotencyKey' => str_repeat('a', 32), 'email' => 'visitor@example.org', 'emailConfirmation' => 'visitor@example.org'])->assertRedirect('http://localhost'.$this->path());

        $call = $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/waitlistEntries')[0];
        $this->assertSame(['email' => 'visitor@example.org'], $call['body']);
        $this->assertSame(str_repeat('a', 32), $call['headers']['Idempotency-Key'] ?? null);
        $this->scriptEvent(self::full(), null);
        $this->assertStringContainsString('data-testid="done">'.WaitlistWords::JOINED, (string) $this->get($this->sessionPage($this->path()))->getContent(), 'What the press did is the page\'s notice.');
    }

    public function test_a_member_joins_sending_nothing_and_comes_back_to_the_event(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/waitlistEntries', 201, $this->entry('waiting', 1));

        $this->post($this->path().'/waitlist-entries', ['idempotencyKey' => str_repeat('b', 32)])->assertRedirect('http://localhost'.$this->path());

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/waitlistEntries')[0]['body']);
    }

    public function test_a_refused_join_is_drawn_on_the_panel_in_the_servers_words(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/waitlistEntries', 409, A::refusal('sessionNotFull', 'Seats are still left at this session. Register in place of waiting.'));

        $this->post($this->path().'/waitlist-entries', ['idempotencyKey' => str_repeat('c', 32)])->assertRedirect('http://localhost'.$this->path());

        $this->scriptEvent(self::full(), self::yours(false, 'sessionFull', 'This session is full.'));
        $this->assertStringContainsString('Seats are still left at this session. Register in place of waiting.', $this->side());
    }

    public function test_leaving_ends_the_place_and_comes_back_to_the_event(): void
    {
        $this->signInAsMember();
        $this->api->respond('DELETE', '/api/v1/sessionWaitlistEntries/'.$this->entryId, 200, $this->entry('left', null));

        $this->delete($this->path().'/waitlist-entries/'.$this->entryId, ['etag' => '"r0a0b0c0d0e0f00112233445566778899"'])->assertRedirect('http://localhost'.$this->path());

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/sessionWaitlistEntries/'.$this->entryId));
    }

    public function test_a_member_joins_in_place_and_the_side_and_the_facts_redraw_with_their_place(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/waitlistEntries', 201, $this->entry('waiting', 3));

        $this->call('POST', $this->path().'/waitlist-entries', ['idempotencyKey' => str_repeat('e', 32)], [], [], InPlace::pressed(ShowSession::WAITLIST, url($this->path())))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url($this->path()));
        $this->scriptEvent(self::full(), [...self::yours(false, 'sessionFull', 'This session is full.'), 'waitlistEntry' => $this->entry('waiting', 3)]);
        $html = (string) $this->get($this->sessionPage($this->path()), InPlace::read(ShowSession::WAITLIST))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowSession::WAITLIST);
        $this->assertStringContainsString('You are 3rd on the waiting list.', $parts['eventYours']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.WaitlistWords::JOINED.'</div>', $html);
        $this->assertStringContainsString(SessionPanel::WAITLIST_IN_TURN, $parts[ShowSession::ABOUT], 'The line of how a seat is given out is now the place\'s.');
        $this->assertStringContainsString('data-mh-target="'.ShowSession::WAITLIST.'"', $parts['eventYours'], 'Leave names the same parts.');
    }

    public function test_a_member_leaves_in_place_and_the_side_offers_to_join_again(): void
    {
        $this->signInAsMember();
        $this->api->respond('DELETE', '/api/v1/sessionWaitlistEntries/'.$this->entryId, 200, $this->entry('left', null));

        $this->call('DELETE', $this->path().'/waitlist-entries/'.$this->entryId, ['etag' => '"r0a0b0c0d0e0f00112233445566778899"'], [], [], InPlace::pressed(ShowSession::WAITLIST, url($this->path())))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url($this->path()));
        $this->scriptEvent(self::full(), self::yours(false, 'sessionFull', 'This session is full.'));
        $html = (string) $this->get($this->sessionPage($this->path()), InPlace::read(ShowSession::WAITLIST))->assertOk()->getContent();

        $side = InPlace::parts($html, ShowSession::WAITLIST)['eventYours'];
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.WaitlistWords::LEFT.'</div>', $html);
        $this->assertStringContainsString('>'.WaitlistWords::JOIN.'</button>', $side);
    }

    public function test_a_visitor_joins_in_place_and_the_side_says_so_without_the_address_typed(): void
    {
        $this->scriptEvent(self::full(), null);
        $this->assertStringContainsString('data-mh-target="'.ShowSession::NONMEMBER_WAITLIST.'" data-testid="eventJoinWaitlist"', (string) $this->get($this->sessionPage($this->path()))->getContent());
        $this->api->forgetResponses();
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/waitlistEntries', 201, ['id' => $this->entryId, 'etag' => '"r35551bcd9f63dcd5555a6e1206bd86dd"', 'session' => ['id' => $this->sessionId, 'etag' => '"r122b5548cd79eff0f9b33b088563d13f"', 'name' => 'Sample class'], 'quantity' => 1, 'state' => 'waiting']);

        $this->call('POST', $this->path().'/waitlist-entries', ['idempotencyKey' => str_repeat('f', 32), 'email' => 'visitor@example.org', 'emailConfirmation' => 'visitor@example.org'], [], [], InPlace::pressed(ShowSession::NONMEMBER_WAITLIST, url($this->path())))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url($this->path()));
        $this->scriptEvent(self::full(), null);
        $html = (string) $this->get($this->sessionPage($this->path()), InPlace::read(ShowSession::NONMEMBER_WAITLIST))->assertOk()->getContent();

        $side = InPlace::part($html, ShowSession::NONMEMBER_WAITLIST);
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.WaitlistWords::JOINED.'</div>', $html, 'What the press did is the page\'s notice.');
        $this->assertStringContainsString('aria-live="polite"', explode('>', $side)[0], 'The side is a polite live region, so a screen reader hears it.');
        $this->assertStringNotContainsString('visitor@example.org', $html, 'Nothing redrawn repeats the address typed.');
    }

    public function test_taking_the_seat_and_registering_are_pages_of_their_own_and_name_no_part(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(self::full(), [...self::yours(false, 'sessionFull', 'This session is full.'), 'waitlistEntry' => $this->entry('offered', 1, CarbonImmutable::now('UTC')->addMinutes(30))]);

        $this->assertStringContainsString('data-mh-page="" data-testid="eventTakeSeat"', $this->side());
    }

    public function test_taking_a_free_seat_opens_its_purchase_completes_it_and_comes_back_registered(): void
    {
        $this->signInAsMember();
        $purchaseId = A::id('purchase');
        $this->api->respond('POST', '/api/v1/sessionWaitlistEntries/'.$this->entryId.'/purchases', 201, ['purchase' => self::purchase($purchaseId, $this->sessionId), 'secret' => self::SECRET]);
        $this->api->respond('POST', '/api/v1/purchases/'.$purchaseId.'/complete', 200, self::purchase($purchaseId, $this->sessionId, ['state' => 'completed', 'completedAt' => A::MOMENT]));

        $this->post($this->path().'/waitlist-entries/'.$this->entryId.'/purchases', ['idempotencyKey' => str_repeat('d', 32)])->assertRedirect('http://localhost'.$this->path());

        $accept = $this->api->callsTo('POST', '/api/v1/sessionWaitlistEntries/'.$this->entryId.'/purchases')[0];
        $this->assertSame([], $accept['body'], 'The person is on record: nothing typed is sent.');
        $this->assertSame(str_repeat('d', 32), $accept['headers']['Idempotency-Key'] ?? null);
        $this->assertSame(['secret' => self::SECRET], $this->api->callsTo('POST', '/api/v1/purchases/'.$purchaseId.'/complete')[0]['body']);
        $this->assertSame($purchaseId, $this->app->make(HeldPurchases::class)->find($this->sessionId)['purchaseId'] ?? null, 'Kept, as a seat held for another card is.');
    }

    public function test_a_seat_offered_lists_the_attendees_and_taking_it_sends_who_was_ticked(): void
    {
        $adult = A::personSummary('adult', 'Sample Partner');
        $child = A::personSummary('child', 'Sample Child');
        $this->signInAsMember();
        $this->scriptEvent(self::full(), [...self::yours(false, 'sessionFull', 'This session is full.'), 'waitlistEntry' => $this->entry('offered', 1, CarbonImmutable::now('UTC')->addMinutes(30)),
            'others' => [C::other($adult), C::other($child, under18: true)]]);

        $this->assertInOrder($this->side(), ['data-testid="eventTakeSeat"', 'Attendees', 'Me, Sample Member', 'Sample Partner', 'Sample Child', MemberSide::UNDER_18, '>'.WaitlistWords::TAKE.'</button>']);

        $purchaseId = A::id('purchase');
        $this->api->respond('POST', '/api/v1/sessionWaitlistEntries/'.$this->entryId.'/purchases', 201, ['purchase' => self::purchase($purchaseId, $this->sessionId), 'secret' => self::SECRET]);
        $this->api->respond('POST', '/api/v1/purchases/'.$purchaseId.'/complete', 200, self::purchase($purchaseId, $this->sessionId, ['state' => 'completed', 'completedAt' => A::MOMENT]));
        $this->post($this->path().'/waitlist-entries/'.$this->entryId.'/purchases', ['idempotencyKey' => str_repeat('e', 32), 'whoAsked' => '1', 'who' => [$adult['id'], $child['id']]])->assertRedirect('http://localhost'.$this->path());

        $this->assertSame(['attends' => false, 'attendeeIds' => [$adult['id'], $child['id']]], $this->api->callsTo('POST', '/api/v1/sessionWaitlistEntries/'.$this->entryId.'/purchases')[0]['body'], 'The person does not attend; the others ticked go as attendees.');
    }

    /**
     * The member's side as the session's page draws it.
     */
    private function side(): string
    {
        return self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventRegisterMember');
    }

    /**
     * Script readSession's answer: a free class a week away, with these fields.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @param  ?array<string, mixed>  $yours  What it is to the caller; null for a visitor.
     */
    private function scriptEvent(array $fields, ?array $yours): void
    {
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $this->api->respond('GET', '/api/v1/sessions/'.$this->sessionId, 200, C::session('event', 'Sample class', $starts, [
            'priceFor' => $yours === null ? 'nonmember' : 'member',
            'pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(0), null),
            'waitlistMode' => 'inTurn',
            'yours' => $yours,
            ...$fields,
        ]));
    }

    /**
     * The seats of a full session whose waiting list is open.
     *
     * @return array<string, mixed>
     */
    private static function full(): array
    {
        return ['seats' => ['limit' => 8, 'left' => 0, 'status' => 'full', 'waitlistOpen' => true, 'reservedForWaitlistUntil' => null]];
    }

    /**
     * What the session is to the caller, as the server answers it.
     *
     * @param  bool  $may  Whether they may register.
     * @param  ?string  $code  What is missing; null for nothing.
     * @param  string  $words  Its words.
     * @return array<string, mixed>
     */
    private static function yours(bool $may, ?string $code = null, string $words = ''): array
    {
        return [
            'registration' => null, 'mayRegister' => $may,
            'missing' => $code === null ? null : ['code' => $code, 'words' => $words], 'toSign' => [],
            'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false,
        ];
    }

    /**
     * The person's place, as the server answers it to them.
     *
     * @param  string  $state  Where it stands.
     * @param  ?int  $position  Its place in line; null for one ended.
     * @param  ?\DateTimeImmutable  $offerEnds  Until when a seat is offered; null for none.
     * @return array<string, mixed>
     */
    private function entry(string $state, ?int $position, ?\DateTimeImmutable $offerEnds = null): array
    {
        return array_filter([
            'id' => $this->entryId,
            'etag' => '"r35551bcd9f63dcd5555a6e1206bd86dd"', 'session' => ['id' => $this->sessionId, 'etag' => '"r122b5548cd79eff0f9b33b088563d13f"', 'name' => 'Sample class'], 'quantity' => 1, 'state' => $state,
            'person' => A::personSummary('signedIn', 'Sample Member'), 'position' => $position,
            'offerExpiresAt' => $offerEnds?->format(C::MOMENT), 'offerShared' => $offerEnds === null ? null : false,
            'createdAt' => A::MOMENT, 'endedAt' => $state === 'left' ? A::MOMENT : null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * A purchase of one free seat, as the server answers it.
     *
     * @param  string  $purchaseId  Its id.
     * @param  string  $sessionId  Its session.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function purchase(string $purchaseId, string $sessionId, array $fields = []): array
    {
        $money = C::money(0);

        return CreditAnswers::purchase([
            'id' => $purchaseId,
            'etag' => '"r5213841f9ad68bc88d263a44d46729a8"', 'type' => 'registration', 'state' => 'open', 'expiresAt' => CarbonImmutable::now('UTC')->addMinutes(10)->format(C::MOMENT),
            'subject' => ['type' => 'event', 'id' => $sessionId, 'etag' => '"r92d8cab2517863f087cc8f98c48aef8b"', 'name' => 'Sample class'], 'quantity' => 1,
            'price' => ['lines' => [], 'beforeTax' => $money, 'tax' => $money, 'total' => $money],
            'discountCodeApplied' => false, 'paymentUnderWay' => false, 'savesMethod' => false, 'checkoutUse' => 'singlePayments', 'agreements' => [], 'checkoutId' => null, 'made' => [], 'unfulfilledReason' => null, 'refund' => null,
            'createdAt' => A::MOMENT, 'completedAt' => null, 'canceledAt' => null, ...$fields,
        ]);
    }

    /**
     * The session's page's path.
     */
    private function path(): string
    {
        return '/sessions/'.$this->sessionId;
    }

    /**
     * Assert that the parts are in the page in this order.
     *
     * @param  string  $html  The page or a part of it.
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

    /**
     * The element whose id or test id is given, as the page draws it.
     *
     * @param  string  $html  The page.
     * @param  string  $id  The element's id.
     */
    private static function part(string $html, string $id): string
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $element = $document->getElementById($id) ?? $document->querySelector('[data-testid="'.$id.'"]');
        self::assertNotNull($element, 'The page draws '.$id.'.');

        return $document->saveHtml($element);
    }
}
