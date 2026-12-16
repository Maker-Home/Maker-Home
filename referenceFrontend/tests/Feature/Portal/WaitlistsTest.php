<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Registrations\WaitlistsReader;
use App\Http\Controllers\Public\Sessions\WaitlistWords;
use App\Http\Middleware\RespondToModal;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;

/**
 * The part "Waiting lists" of the person's page of registrations (docs/design.md EVT-31, POR-8): drawn
 * only where they stand on a waiting list, each session with its day, their place or the seat offered and
 * until when, and the buttons the session's panel has. "Take the seat" goes on to the session's page as
 * registering does; "Leave the waiting list" acts in place, redrawing the part, with what it did as the
 * notice and a refusal at the top of the part.
 */
final class WaitlistsTest extends PortalTestCase
{
    public function test_each_waiting_list_is_drawn_with_its_day_the_place_or_the_offer_and_the_buttons(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([]));
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/sessionWaitlistEntries', 200, A::list([
            self::entry('waits', 'waitclass', 'Waiting class', 'waiting', 4),
            self::entry('offer', 'offerclass', 'Offered class', 'offered', 1, CarbonImmutable::now('UTC')->addMinutes(30)),
            self::entry('gone', 'goneclass', 'Left class', 'left', null),
        ]));
        $this->api->respond('GET', '/api/v1/sessions/'.A::id('waitclass'), 200, C::session('waitclass', 'Waiting class', $starts));
        $this->api->respond('GET', '/api/v1/sessions/'.A::id('offerclass'), 200, C::session('offerclass', 'Offered class', $starts->addDays(1)));

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        $this->assertInOrder($html, [
            'Upcoming', '>Waiting lists<',
            'Waiting class', $starts->format('D j F'), 'You are 4th on the waiting list.', WaitlistWords::LEAVE,
            'Offered class', $starts->addDays(1)->format('D j F'), 'A seat is offered to you until ',
            'action="http://localhost/sessions/'.A::id('offerclass').'/waitlist-entries/'.A::id('offer').'/purchases"', WaitlistWords::TAKE, WaitlistWords::LEAVE,
            'Past and canceled',
        ]);
        $this->assertStringNotContainsString('Left class', $html, 'A place that ended is not drawn.');
        $this->assertStringContainsString('action="http://localhost/sessions/'.A::id('waitclass').'/waitlist-entries/'.A::id('waits').'"', $html);
    }

    public function test_each_rows_take_the_seat_carries_its_own_key(): void
    {
        $this->signInAsMember();
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/sessionWaitlistEntries', 200, A::list([
            self::entry('one', 'oneclass', 'One class', 'offered', 1, CarbonImmutable::now('UTC')->addMinutes(30)),
            self::entry('two', 'twoclass', 'Two class', 'offered', 1, CarbonImmutable::now('UTC')->addMinutes(40)),
        ]));
        $this->api->respond('GET', '/api/v1/sessions/'.A::id('oneclass'), 200, C::session('oneclass', 'One class', $starts));
        $this->api->respond('GET', '/api/v1/sessions/'.A::id('twoclass'), 200, C::session('twoclass', 'Two class', $starts->addDays(1)));

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        preg_match_all('#data-testid="eventTakeSeat">.*?name="idempotencyKey" value="([0-9a-f]{32})"#s', $html, $keys);
        $this->assertCount(2, $keys[1]);
        $this->assertNotSame($keys[1][0], $keys[1][1]);
    }

    public function test_leaving_acts_in_place_redrawing_the_part_and_a_refusal_is_drawn_in_it(): void
    {
        $this->signInAsMember();
        $page = url('/portal/registrations');
        $leave = '/sessions/'.A::id('waitclass').'/waitlist-entries/'.A::id('waits');
        $this->api->respond('DELETE', '/api/v1/sessionWaitlistEntries/'.A::id('waits'), 200, self::entry('waits', 'waitclass', 'Waiting class', 'left', null));

        $this->call('DELETE', $leave, ['etag' => '"r0a0b0c0d0e0f00112233445566778899"'], [], [], InPlace::pressed(WaitlistsReader::PART, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/sessionWaitlistEntries', 200, A::list([]));
        $html = (string) $this->get('/portal/registrations', InPlace::read(WaitlistsReader::PART))->assertOk()->getContent();

        $this->assertStringNotContainsString('Waiting lists', InPlace::part($html, WaitlistsReader::PART), 'The part is drawn empty, so it can be drawn again.');
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.WaitlistWords::LEFT.'</div>', $html);

        $this->api->forgetResponses();
        $this->signInAsMember();
        $this->api->respond('DELETE', '/api/v1/sessionWaitlistEntries/'.A::id('waits'), 404, A::refusal('notFound', 'You are no longer on this waiting list.'));
        $this->call('DELETE', $leave, ['etag' => '"r0a0b0c0d0e0f00112233445566778899"'], [], [], InPlace::pressed(WaitlistsReader::PART, $page))->assertRedirect($page);
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/sessionWaitlistEntries', 200, A::list([]));
        $html = (string) $this->get('/portal/registrations', InPlace::read(WaitlistsReader::PART))->assertOk()->getContent();

        $this->assertStringContainsString('You are no longer on this waiting list.', InPlace::part($html, WaitlistsReader::PART));
    }

    public function test_a_person_on_no_waiting_list_sees_no_such_part(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/sessionWaitlistEntries', 200, A::list([]));

        $this->get('/portal/registrations')->assertOk()->assertDontSee('Waiting lists');
    }

    /**
     * A place on a session's waiting list, as the server lists it to its person.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $sessionWord  The word its session's id is made from.
     * @param  string  $title  The session's title.
     * @param  string  $state  Where it stands.
     * @param  ?int  $position  Its place in line; null for one ended.
     * @param  ?\DateTimeImmutable  $offerEnds  Until when a seat is offered; null for none.
     * @return array<string, mixed>
     */
    private static function entry(string $word, string $sessionWord, string $title, string $state, ?int $position, ?\DateTimeImmutable $offerEnds = null): array
    {
        return array_filter([
            'id' => A::id($word),
            'etag' => '"r552d9f67c7ca103826d60772145f7678"', 'session' => ['id' => A::id($sessionWord), 'etag' => '"rcc5ec941b3470e55d40fbb99325223e5"', 'name' => $title], 'quantity' => 1, 'state' => $state,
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
