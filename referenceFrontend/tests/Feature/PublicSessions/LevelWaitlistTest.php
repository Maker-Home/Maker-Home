<?php

declare(strict_types=1);

namespace Tests\Feature\PublicSessions;

use App\Http\Controllers\Public\Sessions\NonmemberSide;
use App\Http\Controllers\Public\Sessions\WaitlistWords;
use App\Support\Sessions\PricingLevelChoices;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\PricingLevelAnswers as Levels;

/**
 * Waiting for a pricing level on a session's panel (docs/design.md EVT-31, EVT-43): at a session that limits
 * its seats by numbers on its levels, a sold-out level with a number has its own "Join the waiting list for"
 * beside the form that registers at the levels with seats, and the press sends the level's id; a place in a
 * level's list is said with its level and position; a seat offered from it is taken at that level, with no
 * choice drawn; a visitor at a full session chooses the level whose list they join, and a visitor at a session
 * with seats left at another level joins a sold-out level's list from under the form that registers.
 */
final class LevelWaitlistTest extends PortalTestCase
{
    /** The second level, which has a number. */
    private const string VIP = 'Leveel02';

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

    public function test_a_sold_out_level_with_a_number_offers_its_own_list_beside_the_form_that_registers(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(false, self::yours(true));

        $side = $this->side();

        $this->assertStringContainsString('>Register</button>', $side);
        $join = self::part($side, 'eventLevelWaitlists');
        $this->assertSame(1, substr_count($join, 'data-testid="eventJoinLevelWaitlist"'), 'Only the sold-out level with a number has a list.');
        $this->assertStringContainsString('name="'.WaitlistWords::LEVEL_FIELD.'" value="'.self::VIP.'"', $join);
        $this->assertStringContainsString('>'.WaitlistWords::joinLevel('VIP').'</button>', $join);
    }

    public function test_at_a_full_event_each_sold_out_level_has_its_own_join_and_the_press_sends_the_level(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(true, self::yours(false, 'sessionFull'));

        $side = $this->side();

        $this->assertSame(2, substr_count($side, 'data-testid="eventJoinLevelWaitlist"'));
        $this->assertStringNotContainsString('>'.WaitlistWords::JOIN.'</button>', $side, 'The session has no list of its own.');
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/waitlistEntries', 201, $this->entry('waiting', 1));

        $this->post('/sessions/'.$this->sessionId.'/waitlist-entries', ['idempotencyKey' => str_repeat('b', 32), WaitlistWords::LEVEL_FIELD => self::VIP])->assertRedirect('http://localhost/sessions/'.$this->sessionId);

        $this->assertSame(['pricingLevelId' => self::VIP], $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/waitlistEntries')[0]['body']);
    }

    public function test_a_place_in_a_levels_list_is_said_with_its_level_and_position_over_the_form_that_registers(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(false, [...self::yours(true), 'waitlistEntry' => $this->entry('waiting', 2)]);

        $side = $this->side();

        $this->assertStringContainsString('You are 2nd on the waiting list for VIP.', $side);
        $this->assertStringContainsString('>Register</button>', $side);
        $this->assertStringContainsString(WaitlistWords::LEAVE, $side);
        $this->assertStringNotContainsString('eventJoinLevelWaitlist', $side, 'A person holding a place joins no other.');
    }

    public function test_a_seat_offered_from_a_levels_list_is_taken_at_that_level_with_no_choice(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(true, [...self::yours(false, 'sessionFull'), 'waitlistEntry' => $this->entry('offered', 1, CarbonImmutable::now('UTC')->addMinutes(30))]);

        $take = self::part($this->side(), 'eventTakeSeat');

        $this->assertStringNotContainsString('eventLevelChoice', $take);
        $this->assertStringContainsString('name="'.PricingLevelChoices::OF_FIELD.'['.PricingLevelChoices::SELF.']" value="'.self::VIP.'"', $take);
        $this->assertStringContainsString('A seat at VIP is offered to you until ', $this->side());
    }

    public function test_a_visitor_at_a_full_event_chooses_the_level_whose_list_they_join(): void
    {
        $this->scriptEvent(true, null);
        $side = self::part((string) $this->get($this->sessionPage('/sessions/'.$this->sessionId))->assertOk()->getContent(), 'eventRegisterNonmember');
        $this->assertStringContainsString('data-testid="eventWaitlistLevel"', $side);
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/waitlistEntries', 201, ['id' => $this->entryId, 'etag' => '"r35551bcd9f63dcd5555a6e1206bd86dd"', 'session' => ['id' => $this->sessionId, 'etag' => '"r914b744de10f39a2e743fa95293e801b"', 'name' => 'Sample class'], 'quantity' => 1, 'state' => 'waiting']);

        $this->post('/sessions/'.$this->sessionId.'/waitlist-entries', ['idempotencyKey' => str_repeat('a', 32), 'email' => 'visitor@example.org', 'emailConfirmation' => 'visitor@example.org', WaitlistWords::LEVEL_FIELD => self::VIP]);

        $this->assertSame(['pricingLevelId' => self::VIP, 'email' => 'visitor@example.org'], $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/waitlistEntries')[0]['body']);
    }

    public function test_a_visitor_joins_a_sold_out_levels_list_under_the_form_while_another_level_has_seats(): void
    {
        $this->scriptEvent(false, null);
        $side = self::part((string) $this->get($this->sessionPage('/sessions/'.$this->sessionId))->assertOk()->getContent(), 'eventRegisterNonmember');
        $this->assertStringContainsString('data-testid="eventPurchaseForm"', $side, 'The form registers at the level with seats.');
        $join = self::part($side, 'eventVisitorLevelWaitlist');
        $this->assertStringContainsString(NonmemberSide::SOLD_OUT_LINE, $join);
        $this->assertStringContainsString('name="emailConfirmation"', $join);
        $this->assertStringContainsString('value="'.self::VIP.'"', $join);
        $this->assertStringNotContainsString('value="'.Levels::ID.'"', $join, 'A level with seats has no list to join.');
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/waitlistEntries', 201, ['id' => $this->entryId, 'etag' => '"r35551bcd9f63dcd5555a6e1206bd86dd"', 'session' => ['id' => $this->sessionId, 'etag' => '"r914b744de10f39a2e743fa95293e801b"', 'name' => 'Sample class'], 'quantity' => 1, 'state' => 'waiting']);

        $this->post('/sessions/'.$this->sessionId.'/waitlist-entries', ['idempotencyKey' => str_repeat('d', 32), 'email' => 'visitor@example.org', 'emailConfirmation' => 'visitor@example.org', WaitlistWords::LEVEL_FIELD => self::VIP])
            ->assertRedirect('http://localhost/sessions/'.$this->sessionId);

        $this->assertSame(['pricingLevelId' => self::VIP, 'email' => 'visitor@example.org'], $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/waitlistEntries')[0]['body']);
    }

    /**
     * The member's side as the session's page draws it.
     */
    private function side(): string
    {
        return self::part((string) $this->get($this->sessionPage('/sessions/'.$this->sessionId))->assertOk()->getContent(), 'eventRegisterMember');
    }

    /**
     * Script readSession's answer: a free class a week away that limits its seats by its two levels, VIP
     * sold out, and Regular too where the session is full.
     *
     * @param  bool  $full  Whether every level is sold out.
     * @param  ?array<string, mixed>  $yours  What it is to the caller; null for a visitor.
     */
    private function scriptEvent(bool $full, ?array $yours): void
    {
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $this->api->respond('GET', '/api/v1/sessions/'.$this->sessionId, 200, C::session('event', 'Sample class', $starts, [
            'etag' => '"ra85fe1a6b1857ff70ac30e987d730de9"',
            'priceFor' => $yours === null ? 'nonmember' : 'member',
            'severalPricingLevels' => true,
            'pricingLevels' => [
                Levels::level(Levels::ID, 'Regular', C::money(0), C::money(0), null, ['limit' => 4, 'soldOut' => $full]),
                Levels::level(self::VIP, 'VIP', C::money(0), C::money(0), null, ['limit' => 1, 'soldOut' => true]),
            ],
            'seats' => ['limit' => 5, 'left' => $full ? 0 : 1, 'status' => $full ? 'full' : 'few', 'waitlistOpen' => $full, 'reservedForWaitlistUntil' => null],
            'waitlistMode' => 'inTurn',
            'yours' => $yours,
        ]));
    }

    /**
     * What the session is to the caller, as the server answers it.
     *
     * @param  bool  $may  Whether they may register.
     * @param  ?string  $code  What is missing; null for nothing.
     * @return array<string, mixed>
     */
    private static function yours(bool $may, ?string $code = null): array
    {
        return [
            'registration' => null, 'mayRegister' => $may,
            'missing' => $code === null ? null : ['code' => $code, 'words' => 'This session is full.'], 'toSign' => [],
            'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false,
        ];
    }

    /**
     * The person's place in the VIP list, as the server answers it to them.
     *
     * @param  string  $state  Where it stands.
     * @param  int  $position  Its place in line.
     * @param  ?\DateTimeImmutable  $offerEnds  Until when a seat is offered; null for none.
     * @return array<string, mixed>
     */
    private function entry(string $state, int $position, ?\DateTimeImmutable $offerEnds = null): array
    {
        return array_filter([
            'id' => $this->entryId,
            'etag' => '"r35551bcd9f63dcd5555a6e1206bd86dd"', 'session' => ['id' => $this->sessionId, 'etag' => '"r914b744de10f39a2e743fa95293e801b"', 'name' => 'Sample class'], 'quantity' => 1, 'state' => $state,
            'person' => A::personSummary('signedIn', 'Sample Member'), 'position' => $position,
            'offerExpiresAt' => $offerEnds?->format(C::MOMENT), 'offerShared' => $offerEnds === null ? null : false,
            'createdAt' => A::MOMENT, 'pricingLevel' => Levels::summary('VIP', self::VIP),
        ], static fn (mixed $value): bool => $value !== null);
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
