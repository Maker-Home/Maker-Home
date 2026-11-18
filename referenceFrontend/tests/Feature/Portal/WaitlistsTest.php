<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Public\Events\WaitlistWords;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;

/**
 * The part "Waiting lists" of the person's page of registrations (docs/design.md EVT-31, POR-8): drawn
 * only where they stand on a waiting list, each event with its day, their place or the seat offered and
 * until when, and the buttons the event's panel has, which go back to the event's page.
 */
final class WaitlistsTest extends PortalTestCase
{
    public function test_each_waiting_list_is_drawn_with_its_day_the_place_or_the_offer_and_the_buttons(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/eventRegistrations', 200, A::list([]));
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/eventWaitlistEntries', 200, A::list([
            self::entry('waits', 'waitclass', 'Waiting class', 'waiting', 4),
            self::entry('offer', 'offerclass', 'Offered class', 'offered', 1, CarbonImmutable::now('UTC')->addMinutes(30)),
            self::entry('gone', 'goneclass', 'Left class', 'left', null),
        ]));
        $this->api->answer('GET', '/api/v1/events/'.A::id('waitclass'), 200, C::event('waitclass', 'Waiting class', $starts));
        $this->api->answer('GET', '/api/v1/events/'.A::id('offerclass'), 200, C::event('offerclass', 'Offered class', $starts->addDays(1)));

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        $this->assertInOrder($html, [
            'Upcoming', '>Waiting lists<',
            'Waiting class', $starts->format('D j F'), 'You are 4th on the waiting list.', WaitlistWords::LEAVE,
            'Offered class', $starts->addDays(1)->format('D j F'), 'A seat is offered to you until ',
            'action="http://localhost/events/'.A::id('offerclass').'/waitlistEntries/'.A::id('offer').'/purchases"', WaitlistWords::TAKE, WaitlistWords::LEAVE,
            'Past and canceled',
        ]);
        $this->assertStringNotContainsString('Left class', $html, 'A place that ended is not drawn.');
        $this->assertStringContainsString('action="http://localhost/events/'.A::id('waitclass').'/waitlistEntries/'.A::id('waits').'"', $html);
    }

    public function test_a_person_on_no_waiting_list_sees_no_such_part(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/eventRegistrations', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/eventWaitlistEntries', 200, A::list([]));

        $this->get('/portal/registrations')->assertOk()->assertDontSee('Waiting lists');
    }

    /**
     * A place on an event's waiting list, as the server lists it to its person.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $eventWord  The word its event's id is made from.
     * @param  string  $title  The event's title.
     * @param  string  $state  Where it stands.
     * @param  ?int  $position  Its place in line; null for one ended.
     * @param  ?\DateTimeImmutable  $offerEnds  Until when a seat is offered; null for none.
     * @return array<string, mixed>
     */
    private static function entry(string $word, string $eventWord, string $title, string $state, ?int $position, ?\DateTimeImmutable $offerEnds = null): array
    {
        return array_filter([
            'id' => A::id($word), 'eventId' => A::id($eventWord), 'eventTitle' => $title, 'quantity' => 1, 'state' => $state,
            'person' => A::personSummary('signedIn', 'Sample Member'), 'position' => $position,
            'offerExpiresAt' => $offerEnds?->format(C::MOMENT), 'offerShared' => $offerEnds === null ? null : false,
            'createdAt' => A::MOMENT, 'endedAt' => $state === 'left' ? A::MOMENT : null,
        ], static fn (mixed $value): bool => $value !== null);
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
