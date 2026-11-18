<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Registrations\Cancellations;
use App\Http\Controllers\Public\Events\MemberSide;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;

/**
 * The member's page of their registrations and the card "Yours" on their home (docs/design.md POR-8,
 * EVT-7): what is coming up first, from the events the server lists as theirs, each with when and where,
 * how it stands and a cancel box that says first what is given back; a registration being paid with no
 * cancel; one the server says may be canceled no more saying it is too late, with no cancel; then the past and canceled ones as the server lists them; one menu entry; canceling from the
 * page; and the card with the next two and the way to the page, drawn only where there is something.
 */
final class RegistrationsTest extends PortalTestCase
{
    public function test_the_page_lists_what_is_coming_with_a_cancel_box_that_says_what_is_given_back_then_the_past_and_canceled(): void
    {
        $this->signInAsMember();
        $this->scriptComing();
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/eventRegistrations', 200, A::list([
            self::registration('coming', 'Coming class', 'confirmed'),
            self::registration('old', 'An old class', 'confirmed'),
            self::registration('dropped', 'A dropped class', 'canceled'),
        ], 'nextPage'));

        $response = $this->get('/portal/registrations')->assertOk();
        $html = (string) $response->getContent();

        $this->assertInOrder($html, [
            '<h1 class="page-title">My registrations</h1>',
            'Upcoming', 'Coming class', 'Area one', 'Registered', 'Cancel my registration',
            'action="http://localhost/portal/registrations/'.A::id('coming').'/cancellation"', 'name="idempotencyKey" value="',
            'Your seat is released, and everything you paid is refunded to your card.',
            'Paid class', MemberSide::PAYING_WORDS,
            'Past and canceled', 'An old class', 'Registered', 'A dropped class', 'Canceled', 'cursor=nextPage',
        ]);
        $this->assertSame(1, substr_count($html, '>Coming class</a>'), 'A registration coming up is not listed again under the past.');
        $this->assertSame(1, substr_count($html, '>Cancel my registration</summary>'), 'A registration being paid offers no cancel.');
        $calls = $this->api->callsTo('GET', '/api/v1/events');
        $this->assertSame('true', $calls[count($calls) - 1]['query']['mine']);
        $this->assertSame('true', $calls[count($calls) - 1]['query']['coming']);
    }

    public function test_a_registration_that_brings_people_says_how_many_coming_up_and_in_the_past(): void
    {
        $this->signInAsMember();
        $this->scriptComing();
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/eventRegistrations', 200, A::list([
            [...self::registration('coming', 'Coming class', 'confirmed'), 'guestCount' => 2],
            [...self::registration('old', 'An old class', 'confirmed'), 'guestCount' => 1],
        ]));

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        $this->assertInOrder($html, ['Coming class', 'You and 2 people you are bringing', 'Past and canceled', 'An old class', 'You and 1 person you are bringing']);
    }

    public function test_a_registration_the_server_says_may_be_canceled_no_more_says_it_is_too_late_and_offers_no_cancel(): void
    {
        $this->signInAsMember();
        $this->scriptComing(mayCancel: false);
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/eventRegistrations', 200, A::list([]));

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        $this->assertInOrder($html, ['Coming class', 'Registered', 'data-testid="comingTooLate">'.MemberSide::TOO_LATE_WORDS.'</p>', 'Paid class']);
        $this->assertStringNotContainsString('Cancel my registration', $html);
        $this->assertStringNotContainsString('/cancellation', $html);
    }

    public function test_with_nothing_coming_the_page_says_so_and_leads_to_the_calendar(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/eventRegistrations', 200, A::list([]));

        $this->get('/portal/registrations')->assertOk()
            ->assertSee('You are not registered for anything upcoming.')
            ->assertSee('Nothing yet.');
    }

    public function test_a_part_the_server_refuses_says_so_in_its_words(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/eventRegistrations', 503, A::refusal('unavailable', 'The member system is busy. Try again in a minute.'));

        $this->get('/portal/registrations')->assertOk()->assertSee('The member system is busy. Try again in a minute.');
    }

    public function test_the_menu_has_one_entry_for_the_page(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/eventRegistrations', 200, A::list([]));

        $bar = self::barOf($this->get('/portal/registrations'));

        $this->assertSame(1, substr_count($bar, '>My registrations<'));
        $this->assertStringContainsString('href="http://localhost/portal/registrations"', $bar);
    }

    public function test_canceling_from_the_page_goes_back_to_it_saying_what_was_given_back(): void
    {
        $this->signInAsMember();
        $id = A::id('coming');
        $this->api->answer('POST', '/api/v1/eventRegistrations/'.$id.'/cancellation', 200, ['registration' => self::registration('coming', 'Coming class', 'canceled'), 'givenBack' => null, 'refundOrderId' => null]);

        $this->post('/portal/registrations/'.$id.'/cancellation', ['idempotencyKey' => str_repeat('ab', 16)])->assertStatus(303)->assertRedirect('http://localhost/portal/registrations')
            ->assertSessionHas('admin.done', Cancellations::DONE);

        $this->assertSame(str_repeat('ab', 16), $this->api->callsTo('POST', '/api/v1/eventRegistrations/'.$id.'/cancellation')[0]['headers']['Idempotency-Key']);
    }

    public function test_a_refused_cancel_is_drawn_on_the_page_in_the_servers_words(): void
    {
        $this->signInAsMember();
        $id = A::id('coming');
        $this->api->answer('POST', '/api/v1/eventRegistrations/'.$id.'/cancellation', 409, A::refusal('paymentUnderWay', 'Your payment is still going through. Cancel once it has.'));
        $this->post('/portal/registrations/'.$id.'/cancellation', ['idempotencyKey' => str_repeat('cd', 16)])->assertStatus(303);
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/eventRegistrations', 200, A::list([]));

        $this->get('/portal/registrations')->assertOk()->assertSee('data-testid="cancelRefused"', false)->assertSee('Your payment is still going through. Cancel once it has.');
    }

    public function test_the_card_yours_on_the_home_shows_the_next_two_and_leads_to_the_page(): void
    {
        $this->signInAsMember();
        $this->scriptComing(third: true);

        $html = (string) $this->get('/portal')->assertOk()->getContent();

        $this->assertInOrder($html, ['data-testid="yoursCard"', 'Yours', 'Coming class', 'Registered', 'Paid class', 'Payment going through', 'href="http://localhost/portal/registrations" data-testid="yoursAll">My registrations</a>']);
        $card = substr($html, (int) strpos($html, 'data-testid="yoursCard"'));
        $this->assertStringNotContainsString('A third class', substr($card, 0, (int) strpos($card, '</section>')));
    }

    public function test_the_card_is_not_drawn_where_nothing_is_coming(): void
    {
        $this->signInAsMember();

        $this->get('/portal')->assertOk()->assertDontSee('data-testid="yoursCard"', false);
    }

    /**
     * Script what listEvents answers with `mine`: a class registered for and a class still being paid.
     *
     * @param  bool  $third  Whether a third class follows them.
     * @param  bool  $mayCancel  Whether the server says the class registered for may be canceled now.
     */
    private function scriptComing(bool $third = false, bool $mayCancel = true): void
    {
        $starts = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+3 days')->setTime(18, 0);
        $yours = static fn (string $word, string $state, bool $may = true): array => ['yours' => ['registrationId' => A::id($word), 'registrationState' => $state, 'mayRegister' => false, 'missing' => null, 'toSign' => null, 'paymentUnderWay' => false, 'mayCancel' => $may, 'waitlistEntry' => null, 'mayTakeAttendance' => false], 'priceFor' => 'member',
            'terms' => ['cancelHoursBefore' => 24, 'refundPercentAfter' => 0, 'fullRefundUntil' => $starts->modify('-1 day')->format('Y-m-d\TH:i:s\Z'), 'registrationClosesAt' => null]];
        $this->api->answer('GET', '/api/v1/events', 200, A::list([
            C::event('comingEvent', 'Coming class', $starts, $yours('coming', 'confirmed', $mayCancel)),
            C::event('paidEvent', 'Paid class', $starts->modify('+1 day'), $yours('paid', 'awaitingPayment')),
            ...($third ? [C::event('thirdEvent', 'A third class', $starts->modify('+2 days'), $yours('third', 'confirmed'))] : []),
        ]));
    }

    /**
     * A registration as listPersonEventRegistrations lists it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its event's title.
     * @param  string  $state  Its state.
     * @return array<string, mixed>
     */
    private static function registration(string $word, string $title, string $state): array
    {
        return [
            'id' => A::id($word), 'eventId' => A::id($word.'Event'), 'eventTitle' => $title,
            'person' => A::personSummary('signedIn', 'Sample Member'), 'registeredBy' => null,
            'state' => $state, 'priceFor' => 'member', 'price' => C::money(2000), 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => null, 'canceledAt' => $state === 'canceled' ? A::MOMENT : null, 'cancelReason' => null, 'mayCancel' => $state !== 'canceled', 'mayCancelUntil' => null, 'guestCount' => 0, 'restsOn' => [], 'heldUp' => [], 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null,
        ];
    }

    /**
     * Assert that the parts are in the page in this order.
     *
     * @param  string  $html  The page.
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
