<?php

declare(strict_types=1);

namespace Tests\Feature\PublicEvents;

use App\Http\Controllers\Public\Events\HeldPurchases;
use App\Http\Controllers\Public\Events\ShowEvent;
use App\Http\Controllers\Public\Events\ShowWalkInNotWorking;
use App\Http\Controllers\Public\Events\WalkInCodes;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;

/**
 * An event walk-in registering and paying on their own phone (docs/design.md EVT-40), with the client's
 * answers scripted: the landing for each status of the code; the event's page with a code kept, drawn with
 * both sides for an event that is full, closed, started or for members, under the line that says until
 * when; each side's call carrying the code, and a call with no code kept carrying none; what the server
 * says is missing; a refusal of the code forgetting it; and the line once the person is registered.
 */
final class WalkInTest extends PortalTestCase
{
    /** The code's secret, as the card's address carries it. */
    private const string SECRET = 'aWalkInSecretOfTwoHundredFiftySixBitsAbcdefghijklmn';

    /** The event's id. */
    private string $eventId;

    /** The code's id. */
    private string $codeId;

    /** When the code runs out. */
    private CarbonImmutable $expiresAt;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->eventId = A::id('event');
        $this->codeId = A::id('walkInCode');
        $this->expiresAt = CarbonImmutable::now('UTC')->startOfMinute()->addMinutes(10);
    }

    public function test_an_open_code_is_kept_for_its_event_and_the_landing_goes_on_to_the_events_page(): void
    {
        $this->scriptCode('open');

        $this->get('/walkIn?code='.$this->codeId.'&secret='.self::SECRET)->assertStatus(303)->assertRedirect('/events/'.$this->eventId);

        $this->assertSame(['secret' => self::SECRET], $this->api->callsTo('GET', '/api/v1/eventWalkInCodes/'.$this->codeId)[0]['query']);
        $this->assertSame([$this->eventId => ['id' => $this->codeId, 'secret' => self::SECRET]], session(WalkInCodes::SESSION));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notOpen(): array
    {
        return ['paying' => ['paying'], 'used' => ['used'], 'ended' => ['ended']];
    }

    #[DataProvider('notOpen')]
    public function test_a_code_that_is_not_open_leads_to_the_page_that_says_it_no_longer_works(string $status): void
    {
        $this->scriptCode($status);

        $this->get('/walkIn?code='.$this->codeId.'&secret='.self::SECRET)->assertStatus(303)->assertRedirect('/walkIn/notWorking');

        $this->assertNull(session(WalkInCodes::SESSION));
    }

    public function test_a_wrong_code_and_a_landing_with_no_secret_lead_to_the_same_page_which_calls_nothing(): void
    {
        $this->api->answer('GET', '/api/v1/eventWalkInCodes/'.$this->codeId, 404, A::refusal('notFound', 'There is no such code.'));

        $this->get('/walkIn?code='.$this->codeId.'&secret='.self::SECRET)->assertRedirect('/walkIn/notWorking');
        $this->get('/walkIn?code='.$this->codeId)->assertRedirect('/walkIn/notWorking');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/eventWalkInCodes/'.$this->codeId));
        $before = count($this->api->callsBesideTheOrganization());

        $page = $this->get('/walkIn/notWorking')->assertOk();

        $this->assertStringContainsString(ShowWalkInNotWorking::TITLE, strip_tags((string) $page->getContent()));
        $this->assertStringContainsString(ShowWalkInNotWorking::WHAT_TO_DO, (string) $page->getContent());
        $this->assertCount($before, $this->api->callsBesideTheOrganization(), 'The page calls nothing.');
        $this->assertNull(session(WalkInCodes::SESSION));
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function lifted(): array
    {
        $now = CarbonImmutable::now('UTC');

        return [
            'full' => [['seats' => ['limit' => 8, 'left' => 0, 'standing' => 'full', 'waitlistOpen' => true, 'reservedForWaitlistUntil' => null]]],
            'closed' => [['terms' => ['cancelHoursBefore' => 24, 'refundPercentAfter' => 0, 'fullRefundUntil' => null, 'registrationClosesAt' => $now->subDay()->format('Y-m-d\TH:i:s\Z')]]],
            'started' => [['starts' => $now->subHour()]],
            'over' => [['starts' => $now->subHours(3), 'over' => true]],
        ];
    }

    /**
     * @param  array<string, mixed>  $fields  What the event says of itself.
     */
    #[DataProvider('lifted')]
    public function test_with_a_code_kept_a_visitor_sees_both_sides_whatever_the_event_says_and_the_line_until_when(array $fields): void
    {
        $this->keepCode();
        $this->scriptCode('open');
        $this->scriptEvent($fields);

        $page = (string) $this->get($this->path())->assertOk()->getContent();

        $this->assertStringContainsString(ShowEvent::WALK_IN_LINE.' '.$this->expiresAt->format('g:i A').'.', $page);
        $nonmember = self::part($page, 'eventRegisterNonmember');
        $this->assertStringContainsString('data-testid="eventPurchaseForm"', $nonmember);
        $this->assertStringNotContainsString('eventJoinWaitlist', $nonmember);
        $this->assertStringNotContainsString('This event is over.', $page);
        $this->assertStringContainsString('id="eventSignInAddress"', self::part($page, 'eventRegisterMember'));
    }

    public function test_with_a_code_kept_an_event_for_members_answered_short_draws_both_sides_with_no_price_and_asks_the_date_of_birth(): void
    {
        $this->keepCode();
        $this->scriptCode('open');
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $short = C::event('event', 'Members night', $starts, ['audience' => 'members', 'whole' => false, 'forWhom' => 'This is for members.']);
        $this->api->fallback('GET', '/api/v1/events/'.$this->eventId, 200, array_intersect_key($short, array_flip(['id', 'title', 'whoCanCome', 'meetings', 'whole', 'forWhom'])));

        $page = (string) $this->get($this->path())->assertOk()->getContent();

        $nonmember = self::part($page, 'eventRegisterNonmember');
        $this->assertStringContainsString('name="dateOfBirth"', $nonmember);
        $this->assertStringContainsString('Continue to payment', $nonmember);
        $this->assertStringNotContainsString('$', strip_tags($nonmember));
        $this->assertStringContainsString('id="eventSignInAddress"', self::part($page, 'eventRegisterMember'));
        $this->assertStringContainsString(ShowEvent::WALK_IN_LINE, $page);
    }

    public function test_the_visitors_press_carries_the_code_and_brings_no_guest(): void
    {
        $this->keepCode();
        $this->scriptEvent(['guestLimit' => 3]);
        $this->scriptCode('open');
        $this->assertStringNotContainsString('name="guestCount"', $this->get($this->path())->getContent() ?: '');
        $purchaseId = A::id('purchase');
        $this->api->answer('POST', '/api/v1/events/'.$this->eventId.'/purchases', 201, ['purchase' => self::purchase($purchaseId, $this->eventId, ['agreements' => [['agreementKey' => 'liabilityWaiver', 'versionNumber' => 1, 'name' => 'Liability waiver', 'attendee' => 0, 'signed' => false, 'required' => true, 'guardianSigns' => false]]]), 'secret' => 'aPurchaseSecretOfAtLeastOneHundredTwentyEightBits00']);

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Person', 'email' => 'person@example.org', 'emailConfirmation' => 'person@example.org', 'guestCount' => '2'])->assertStatus(303);

        $body = $this->api->callsTo('POST', '/api/v1/events/'.$this->eventId.'/purchases')[0]['body'];
        $this->assertSame(['id' => $this->codeId, 'secret' => self::SECRET], $body['walkInCode'] ?? null);
        $this->assertArrayNotHasKey('guestCount', $body);
    }

    public function test_a_press_with_no_code_kept_carries_none(): void
    {
        $this->scriptEvent();
        $this->api->answer('POST', '/api/v1/events/'.$this->eventId.'/purchases', 409, A::refusal('eventFull', 'This class is full.'));

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Person', 'email' => 'person@example.org', 'emailConfirmation' => 'person@example.org'])->assertStatus(303);

        $body = $this->api->callsTo('POST', '/api/v1/events/'.$this->eventId.'/purchases')[0]['body'];
        $this->assertIsArray($body);
        $this->assertArrayNotHasKey('walkInCode', $body);
    }

    public function test_the_members_side_takes_what_the_code_is_to_them_and_its_saved_card_press_carries_the_code(): void
    {
        $this->signInAsMember();
        $this->keepCode();
        $this->scriptCode('open', ['yours' => ['mayRegister' => true, 'missing' => null, 'toSign' => null]]);
        $this->scriptEvent(['priceFor' => 'member', 'prices' => ['member' => C::money(0), 'nonmember' => C::money(3500), 'materialsFee' => null],
            'seats' => ['limit' => 8, 'left' => 0, 'standing' => 'full', 'waitlistOpen' => true, 'reservedForWaitlistUntil' => null],
            'yours' => self::yours(false, 'eventFull', 'This class is full.')]);

        $side = self::part((string) $this->get($this->path())->assertOk()->getContent(), 'eventRegisterMember');

        $this->assertStringContainsString('>Register</button>', $side);
        $this->assertStringNotContainsString('This class is full.', $side);
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/eventRegistrations', 201, ['registrations' => [self::registration('confirmed')], 'charge' => null]);

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('b', 32)])->assertStatus(303);

        $this->assertSame(['eventId' => $this->eventId, 'walkInCode' => ['id' => $this->codeId, 'secret' => self::SECRET]], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/eventRegistrations')[0]['body']);
    }

    public function test_the_members_another_card_press_carries_the_code(): void
    {
        $this->signInAsMember();
        $this->keepCode();
        $this->scriptEvent();
        $this->api->answer('POST', '/api/v1/events/'.$this->eventId.'/purchases', 409, A::refusal('eventCanceled', 'This class is canceled.'));

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('c', 32), 'method' => 'another'])->assertStatus(303);

        $this->assertSame(['walkInCode' => ['id' => $this->codeId, 'secret' => self::SECRET]], $this->api->callsTo('POST', '/api/v1/events/'.$this->eventId.'/purchases')[0]['body']);
        $this->assertNotNull(session(WalkInCodes::SESSION)[$this->eventId] ?? null, 'A refusal of something else keeps the code.');
    }

    public function test_what_the_server_says_is_missing_stands_in_place_of_the_button(): void
    {
        $this->signInAsMember();
        $this->keepCode();
        $this->scriptCode('open', ['yours' => ['mayRegister' => false, 'missing' => ['code' => 'guardianNeeded', 'words' => 'A parent or guardian registers you for this class.'], 'toSign' => null]]);
        $this->scriptEvent(['yours' => self::yours(true)]);

        $side = self::part((string) $this->get($this->path())->assertOk()->getContent(), 'eventRegisterMember');

        $this->assertStringContainsString('A parent or guardian registers you for this class.', $side);
        $this->assertStringNotContainsString('<button', $side);
    }

    public function test_a_refusal_of_the_code_forgets_it_and_the_page_is_drawn_as_for_anybody_with_the_servers_words(): void
    {
        $this->keepCode();
        $this->scriptEvent(['seats' => ['limit' => 8, 'left' => 0, 'standing' => 'full', 'waitlistOpen' => true, 'reservedForWaitlistUntil' => null]]);
        $this->api->answer('POST', '/api/v1/events/'.$this->eventId.'/purchases', 422, A::refusal('walkInCodeRefused', 'This code no longer works. Ask the instructor for a new one.'));

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Person', 'email' => 'person@example.org', 'emailConfirmation' => 'person@example.org'])->assertStatus(303);

        $this->assertSame([], session(WalkInCodes::SESSION));
        $page = (string) $this->get($this->path())->assertOk()->getContent();
        $this->assertStringContainsString('This code no longer works. Ask the instructor for a new one.', $page);
        $this->assertStringContainsString('eventJoinWaitlist', $page, 'Drawn as for anybody: the full class offers its waiting list.');
        $this->assertStringNotContainsString(ShowEvent::WALK_IN_LINE, $page);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/eventWalkInCodes/'.$this->codeId));
    }

    public function test_once_the_member_holds_a_registration_the_page_says_they_are_on_the_roster_and_forgets_the_code(): void
    {
        $this->signInAsMember();
        $this->keepCode();
        $this->scriptCode('used', ['yours' => ['mayRegister' => false, 'missing' => ['code' => 'alreadyRegistered', 'words' => 'You are registered already.'], 'toSign' => null]]);
        $this->scriptEvent(['yours' => self::yours(false, registered: 'confirmed')]);

        $page = (string) $this->get($this->path())->assertOk()->getContent();

        $this->assertStringContainsString(ShowEvent::ON_ROSTER, $page);
        $this->assertStringContainsString('You are registered', $page);
        $this->assertSame([], session(WalkInCodes::SESSION));
    }

    public function test_once_the_visitors_purchase_is_paid_the_page_says_they_are_on_the_roster_and_forgets_the_code(): void
    {
        $purchaseId = A::id('purchase');
        $this->keepCode([HeldPurchases::SESSION => [$this->eventId => ['purchaseId' => $purchaseId, 'secret' => 'aPurchaseSecretOfAtLeastOneHundredTwentyEightBits00', 'children' => 0, 'email' => 'person@example.org']]]);
        $this->scriptCode('used');
        $this->scriptEvent();
        $this->api->answer('GET', '/api/v1/purchases/'.$purchaseId, 200, self::purchase($purchaseId, $this->eventId, ['state' => 'completed', 'completedAt' => A::MOMENT]));

        $page = (string) $this->get($this->path())->assertOk()->getContent();

        $this->assertStringContainsString(ShowEvent::ON_ROSTER, $page);
        $this->assertStringContainsString('You are registered', $page);
        $this->assertSame([], session(WalkInCodes::SESSION));
    }

    /**
     * Keep the code for the event in this browser's session, as the landing keeps it.
     *
     * @param  array<string, mixed>  $more  More of the session.
     */
    private function keepCode(array $more = []): void
    {
        $this->withSession([WalkInCodes::SESSION => [$this->eventId => ['id' => $this->codeId, 'secret' => self::SECRET]], ...$more]);
    }

    /**
     * Script the code's read.
     *
     * @param  string  $status  How it stands.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     */
    private function scriptCode(string $status, array $fields = []): void
    {
        $this->api->fallback('GET', '/api/v1/eventWalkInCodes/'.$this->codeId, 200, [
            'id' => $this->codeId, 'eventId' => $this->eventId, 'createdAt' => A::MOMENT,
            'expiresAt' => $this->expiresAt->format('Y-m-d\TH:i:s\Z'), 'status' => $status, ...$fields,
        ]);
    }

    /**
     * Script readEvent's answer: a class for everyone, one meeting in a week's time unless `starts` says
     * otherwise, with these fields in place of its own.
     *
     * @param  array<string, mixed>  $fields  Fields of the answer in place of the defaults.
     */
    private function scriptEvent(array $fields = []): void
    {
        $starts = $fields['starts'] ?? CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        unset($fields['starts']);
        $this->api->fallback('GET', '/api/v1/events/'.$this->eventId, 200, C::event('event', 'Sample class', $starts, ['dateOfBirthAsked' => false, ...$fields]));
    }

    /**
     * What the event is to the caller, as the server answers it.
     *
     * @param  bool  $may  Whether they may register.
     * @param  ?string  $code  What is missing; null for nothing.
     * @param  string  $words  Its words.
     * @param  ?string  $registered  The state of their registration; null for none.
     * @return array<string, mixed>
     */
    private static function yours(bool $may, ?string $code = null, string $words = '', ?string $registered = null): array
    {
        return [
            'registrationId' => $registered === null ? null : A::id('registration'),
            'registrationState' => $registered,
            'mayRegister' => $may,
            'missing' => $code === null ? null : ['code' => $code, 'words' => $words],
            'toSign' => null, 'paymentUnderWay' => false, 'fullRefundUntil' => null, 'mayCancel' => $registered !== null, 'waitlistEntry' => null,
            'mayMoveOrCancel' => false, 'mayTakeAttendance' => false, 'restsOn' => [], 'heldUp' => [],
        ];
    }

    /**
     * A purchase of one seat, as the server answers it.
     *
     * @param  string  $purchaseId  Its id.
     * @param  string  $eventId  Its event.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function purchase(string $purchaseId, string $eventId, array $fields = []): array
    {
        $money = C::money(3500);

        return [
            'id' => $purchaseId, 'type' => 'eventRegistration', 'state' => 'open', 'expiresAt' => CarbonImmutable::now('UTC')->addMinutes(10)->format('Y-m-d\TH:i:s\Z'),
            'subject' => ['type' => 'event', 'id' => $eventId, 'name' => 'Sample class'], 'quantity' => 1,
            'price' => ['lines' => [['type' => 'classSeat', 'forId' => $eventId, 'words' => 'A seat', 'listPrice' => $money, 'adjustments' => [], 'beforeTax' => $money, 'taxes' => [], 'total' => $money]], 'beforeTax' => $money, 'tax' => C::money(0), 'total' => $money],
            'discountCodeApplied' => false, 'paymentUnderWay' => false, 'savesMethod' => false, 'agreements' => [], 'checkoutId' => null, 'made' => [], 'unfulfilledReason' => null,
            'createdAt' => A::MOMENT, 'completedAt' => null, 'canceledAt' => null, ...$fields,
        ];
    }

    /**
     * A registration as the server answers it.
     *
     * @param  string  $state  Its state.
     * @return array<string, mixed>
     */
    private static function registration(string $state): array
    {
        return [
            'id' => A::id('registration'), 'eventId' => A::id('event'), 'eventTitle' => 'Sample class',
            'person' => A::personSummary('signedIn', 'Sample Member'), 'registeredBy' => A::personSummary('signedIn', 'Sample Member'),
            'state' => $state, 'priceFor' => 'member', 'price' => C::money(0), 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT, 'canceledAt' => null, 'cancelReason' => null, 'fullRefundUntil' => null,
            'mayCancel' => true, 'mayCancelUntil' => null, 'guestCount' => 0, 'restsOn' => [], 'heldUp' => [], 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null,
        ];
    }

    /**
     * The event's page's path.
     */
    private function path(): string
    {
        return '/events/'.$this->eventId;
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
