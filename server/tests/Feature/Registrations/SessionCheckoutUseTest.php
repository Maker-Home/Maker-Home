<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Sessions\SessionRegistration;
use App\Models\Programs\Program;
use App\Models\Sessions\PricingLevel;
use App\Models\Sessions\Session;
use App\Services\Programs\Programs;
use App\Support\Programs\ProgramChange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a session says of the checkout of a purchase of seats at it (docs/design.md PAY-4, EVT-6), the same
 * for every caller: where it is registered for here and a seat at it can cost anything (its member's price,
 * its nonmember's price or its materials fee above zero), the read and the list of sessions give the use the
 * checkout asks and that the purchase saves no card, and the purchase of seats then opened answers the
 * same, whether a visitor, a nonmember or a member starts it (the member's register with another card) or a
 * waiting list's offer is taken. A free session with no fee, one registered for elsewhere or not at all, and
 * the short answer say nothing of it. Money moves, so each case has its test.
 */
final class SessionCheckoutUseTest extends WaitlistTestCase
{
    public function test_a_paid_event_to_a_visitor_asks_single_payments_and_the_purchase_it_starts_agrees(): void
    {
        $session = $this->openClass();

        $this->assertSame(['singlePayments', false], $this->checkoutOf($this->readSession($session)));
        $this->assertSame(['singlePayments', false], $this->startedCheckout($this->buy($session, $this->nonmember())));
    }

    public function test_a_paid_event_to_a_member_asks_single_payments_in_the_read_and_the_list_and_their_purchase_with_another_card_agrees(): void
    {
        $session = $this->openClass();
        [, $as] = $this->signedIn(person: $this->member());

        $this->assertSame(['singlePayments', false], $this->checkoutOf($this->readSession($session, $as)));
        $this->assertSame(['singlePayments', false], $this->listedCheckoutOf($session, $as), 'The list answers as the read.');
        $this->assertSame(['singlePayments', false], $this->startedCheckout($this->buy($session, [], $as)));
    }

    public function test_taking_a_waiting_list_s_offer_opens_a_purchase_that_agrees_with_the_event(): void
    {
        [$session, [$registration]] = $this->fullClass();
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $id = (string) $this->join($session, [], $as)->assertStatus(201)->json('id');
        $this->cancelOne($registration);
        $this->offerSeats();

        $this->assertSame(['singlePayments', false], $this->checkoutOf($this->readSession($session, $as)));
        $taken = $this->callOperation('POST', '/api/v1/sessionWaitlistEntries/'.$id.'/purchases', [], [...$as, 'Idempotency-Key' => 'take-'.$this->unknownId()->value]);
        $this->assertSame(['singlePayments', false], $this->startedCheckout($taken));
    }

    public function test_a_materials_fee_alone_is_paid_for_and_asks_the_checkout(): void
    {
        $session = $this->openClass(nonmember: 0, member: 0, materials: 800);
        [, $as] = $this->signedIn(person: $this->member());

        $this->assertSame(['singlePayments', false], $this->checkoutOf($this->readSession($session, $as)));
        $this->assertSame(['singlePayments', false], $this->startedCheckout($this->buy($session, [], $as)));
    }

    public function test_an_event_free_to_members_and_priced_to_nonmembers_gives_the_fields_to_a_member_too(): void
    {
        $session = $this->openClass(nonmember: 4000, member: 0);
        [, $as] = $this->signedIn(person: $this->member());

        $this->assertSame(['singlePayments', false], $this->checkoutOf($this->readSession($session, $as)), 'A member is told what a purchase of seats asks, though their own seat is free.');
        $this->assertSame(['singlePayments', false], $this->checkoutOf($this->readSession($session)));
    }

    public function test_an_event_with_a_member_s_price_alone_gives_the_fields_to_a_nonmember_and_a_visitor_and_their_purchases_agree(): void
    {
        $session = $this->memberPriceAlone(2000);
        [, $nonmember] = $this->signedIn(person: $this->people->withSignIn());

        $read = $this->readSession($session, $nonmember);
        $this->assertNull($read->json('pricingLevels.0.nonmemberPrice'), 'The event has no nonmember\'s price.');
        $this->assertSame(['singlePayments', false], $this->checkoutOf($read));
        $this->assertSame(['singlePayments', false], $this->checkoutOf($this->readSession($session)));
        $this->assertSame(['singlePayments', false], $this->startedCheckout($this->buy($session, [], $nonmember)));
        $this->assertSame(['singlePayments', false], $this->startedCheckout($this->buy($session, $this->nonmember())));
    }

    public function test_a_free_event_with_no_fee_says_nothing_of_a_checkout(): void
    {
        $session = $this->openClass(nonmember: 0, member: 0);

        $this->assertSame([null, null], $this->checkoutOf($this->readSession($session, $this->signedIn(person: $this->member())[1])));
        $this->assertSame([null, null], $this->checkoutOf($this->readSession($session)));
    }

    public function test_an_event_nobody_registers_for_says_nothing_of_a_checkout(): void
    {
        $session = $this->openClass();
        $program = $this->stored(Program::class)->whereKey($session->program_id)->sole();
        $changed = $this->app->make(Programs::class)->change($program, new ProgramChange(null, null, null, false, null, false, null, null, registration: SessionRegistration::None));
        $this->assertInstanceOf(Program::class, $changed);

        $read = $this->readSession($session);
        $this->assertSame(SessionRegistration::None->value, $read->json('registration'));
        $this->assertSame([null, null], $this->checkoutOf($read));
    }

    public function test_the_short_answer_says_nothing_of_a_checkout(): void
    {
        $session = $this->membersClass();

        $read = $this->readSession($session);
        $this->assertFalse($read->json('whole'));
        $this->assertSame([null, null], $this->checkoutOf($read));
        $this->assertSame(['singlePayments', false], $this->checkoutOf($this->readSession($session, $this->signedIn(person: $this->member())[1])), 'A member is answered the whole event.');
    }

    /**
     * A published session for everyone with a member's price alone and no nonmember's price, as an imported
     * session may carry, which charges a nonmember the member's price. The book asks both of a session it
     * makes, so the nonmember's price is taken off its level, as an import leaves it.
     *
     * @param  int  $member  The member's price, in minor units.
     */
    private function memberPriceAlone(int $member): Session
    {
        $session = $this->openClass(member: $member);
        $level = $this->stored(PricingLevel::class)->where('program_id', $session->program_id)->sole();
        DB::transaction(static function () use ($level): void {
            $level->nonmember_price_amount = null;
            $level->nonmember_price_currency = null;
            $level->save();
        });

        return $session;
    }

    /**
     * Read a session by its id, expecting it.
     *
     * @param  Session  $session  The session.
     * @param  array<string, string>  $headers  Who calls; nobody signed in where none.
     * @return TestResponse<Response>
     */
    private function readSession(Session $session, array $headers = []): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $headers)->assertStatus(200);
    }

    /**
     * What a session answered says of its seats' checkout: its use and whether it saves the card, null for
     * each left out.
     *
     * @param  TestResponse<Response>  $response  A read of the session.
     * @return array{0: mixed, 1: mixed}
     */
    private function checkoutOf(TestResponse $response): array
    {
        $session = (array) $response->json();

        return [$session['checkoutUse'] ?? null, $session['savesMethod'] ?? null];
    }

    /**
     * What the list of sessions says of one session's seats' checkout.
     *
     * @param  Session  $session  The session.
     * @param  array<string, string>  $headers  Who calls.
     * @return array{0: mixed, 1: mixed}
     */
    private function listedCheckoutOf(Session $session, array $headers): array
    {
        $today = CarbonImmutable::now()->utc();
        $listed = $this->callOperation('GET', '/api/v1/sessions?from='.$today->subDay()->format('Y-m-d').'&until='.$today->addDays(30)->format('Y-m-d').'&categoryId='.$this->category->id, headers: $headers)->assertStatus(200);
        foreach ((array) $listed->json('items') as $item) {
            if (is_array($item) && ($item['id'] ?? null) === $session->public_id) {
                return [$item['checkoutUse'] ?? null, $item['savesMethod'] ?? null];
            }
        }
        $this->fail('The event is in the list.');
    }

    /**
     * What a purchase of seats just opened says of its checkout.
     *
     * @param  TestResponse<Response>  $started  The answer that opened it.
     * @return array{0: mixed, 1: mixed}
     */
    private function startedCheckout(TestResponse $started): array
    {
        $started->assertStatus(201);

        return [$started->json('purchase.checkoutUse'), $started->json('purchase.savesMethod')];
    }
}
