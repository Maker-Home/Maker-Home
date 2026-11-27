<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Events\Event;
use App\Models\Events\PricingLevel;
use App\Models\Ledger\Credit;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Support\Memberships\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Seams\FakePriceQuotes;

/**
 * A saved method is charged only what the person was shown (docs/design.md EVT-40): a registration with an
 * event walk-in code carries the amount the code's read gave, and where what the call would charge the
 * person registered is not that amount to the minor unit, it is refused `priceChanged`, nothing is charged
 * and the code stays open, the refusal saying and carrying what the call would charge. A guardian
 * registering a child is held to the child's price, and a price
 * changed between the read and the press is caught. The amount equal, and 0 for a free seat, register. The
 * amount is needed with a code. Where the price quote is refused, the read gives
 * no price, which is apart from a seat that costs nothing.
 */
final class EventWalkInPriceShownTest extends EventWalkInsTestCase
{
    public function test_a_guardian_shown_their_own_price_is_refused_for_a_child_charged_another_and_nothing_is_charged(): void
    {
        $event = $this->openClass(seats: 5);
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        $this->fixture->inGoodStanding(holder: $guardian);
        $this->savedFake($guardian, $this->plugin, 'succeeded');
        $this->signAgreement($guardian);
        $this->signAgreement($child, $guardian);
        $code = $this->code($event);
        $shown = $this->priceRead($code, $guardian);
        $this->assertSame(['amount' => 2500, 'currency' => self::CURRENCY], ApiTestCase::withoutTags($shown), 'The read prices the guardian, a member.');

        $this->assertPriceChanged(fn (): TestResponse => $this->registerFor($child, $guardian, $event, $code, $shown), $event, $code, 4000);

        $this->answered($this->registerFor($child, $guardian, $event, $code, ['amount' => 4000, 'currency' => self::CURRENCY]), 201, 'the child\'s price')->assertJsonPath('charge.amount.amount', 4000);
    }

    public function test_a_price_changed_between_the_read_and_the_press_is_refused_and_the_new_one_registers(): void
    {
        $event = $this->openClass(seats: 5);
        $member = $this->member();
        $code = $this->code($event);
        $shown = $this->priceRead($code, $member);
        $this->byHand($this->stored(PricingLevel::class)->where('event_id', $event->id)->sole(), ['member_price_amount' => 3100]);

        $this->assertPriceChanged(fn (): TestResponse => $this->registerWith($member, $event, $code, ['expectedTotal' => $shown]), $event, $code, 3100);

        $this->assertSame(['amount' => 3100, 'currency' => self::CURRENCY], ApiTestCase::withoutTags($this->priceRead($code, $member)), 'Read again, the new amount.');
        $this->answered($this->registerWith($member, $event, $code, ['expectedTotal' => ['amount' => 3100, 'currency' => self::CURRENCY]]), 201, 'the amount equal')->assertJsonPath('charge.amount.amount', 3100);
    }

    public function test_the_read_takes_the_readers_credit_off_and_the_code_registers_for_what_is_due(): void
    {
        $event = $this->openClass(seats: 5);
        $member = $this->member();
        $this->assertInstanceOf(Credit::class, DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->giveCredit($member, new Money(1000, self::CURRENCY), 'A sample credit.')));
        $code = $this->code($event);
        $read = $this->callOperation('GET', '/api/v1/eventWalkInCodes/'.$code['id'].'?secret='.urlencode($code['secret']), headers: $this->signedIn(person: $member)[1])->assertStatus(200)
            ->assertJsonPath('price.amount', 2500)->assertJsonPath('creditApplied.amount', 1000)->assertJsonPath('amountDue.amount', 1500);
        $anyone = $this->callOperation('GET', '/api/v1/eventWalkInCodes/'.$code['id'].'?secret='.urlencode($code['secret']))->assertStatus(200);
        $this->assertSame([0, $anyone->json('price.amount')], [$anyone->json('creditApplied.amount'), $anyone->json('amountDue.amount')], 'A caller not signed in has no credit.');

        $this->assertPriceChanged(fn (): TestResponse => $this->registerWith($member, $event, $code, ['expectedTotal' => $read->json('price')]), $event, $code, 1500);
        $this->answered($this->registerWith($member, $event, $code), 201, 'what is due')->assertJsonPath('charge.amount.amount', 1500);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->spendableTotal($member));
    }

    public function test_a_free_seat_is_sent_as_0_and_registers_and_anything_else_is_refused(): void
    {
        $event = $this->openClass(seats: 5, nonmember: 0, member: 0);
        $code = $this->code($event);
        $member = $this->member();
        $this->assertPriceChanged(fn (): TestResponse => $this->registerWith($member, $event, $code, ['expectedTotal' => ['amount' => 100, 'currency' => self::CURRENCY]]), $event, $code, 0);

        $this->answered($this->registerWith($member, $event, $code, ['expectedTotal' => ['amount' => 0, 'currency' => self::CURRENCY]]), 201, 'a free seat sent as 0')->assertJsonPath('registrations.0.state', 'confirmed');
    }

    public function test_the_amount_is_needed_with_a_code_and_well_formed(): void
    {
        $event = $this->openClass(seats: 5);
        $member = $this->member();
        $code = $this->code($event);
        $charges = $this->stored(Charge::class)->count();

        foreach ([
            'missing with a code' => ['walkInCode' => $code],
            'an amount that is not a whole number' => ['walkInCode' => $code, 'expectedTotal' => ['amount' => '2500', 'currency' => self::CURRENCY]],
            'no currency' => ['walkInCode' => $code, 'expectedTotal' => ['amount' => 2500]],
        ] as $case => $body) {
            $answer = $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/eventRegistrations', ['eventId' => $event->public_id, ...$body], [...$this->signedIn(person: $member)[1], 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);
            $this->answered($answer, 400, $case);
            $this->assertSame('malformed', $answer->json('error.code'), $case);
            $this->assertArrayHasKey(str_starts_with($case, 'missing') ? 'expectedTotal' : (str_starts_with($case, 'no') ? 'expectedTotal.currency' : 'expectedTotal.amount'), (array) $answer->json('error.fields'), $case);
        }
        $this->assertSame($charges, $this->stored(Charge::class)->count());
        $this->assertSame('open', $this->statusOf($code));
    }

    public function test_a_price_the_quote_refuses_is_left_out_of_the_read_and_a_free_seat_is_read_as_0(): void
    {
        $quotes = new FakePriceQuotes;
        $this->app->instance(PriceQuotes::class, $quotes);
        $priced = $this->openClass(seats: 5, materials: 700);
        $free = $this->openClass(seats: 5, nonmember: 0, member: 0);
        $member = $this->member();
        $freeCode = $this->code($free);
        $this->assertSame(['amount' => 0, 'currency' => self::CURRENCY], ApiTestCase::withoutTags($this->priceRead($freeCode, $member)));

        $quotes->refuseWith(RefusalCode::PriceUnavailable);
        $code = $this->code($priced);
        $read = $this->callOperation('GET', '/api/v1/eventWalkInCodes/'.$code['id'].'?secret='.urlencode($code['secret']), headers: $this->signedIn(person: $member)[1])->assertStatus(200);
        $this->assertNotNull($read->json('event'), 'The event is given.');
        $this->assertArrayNotHasKey('price', (array) $read->json(), 'No price where it cannot be said.');
    }

    /**
     * The price a code's read gives a person.
     *
     * @param  array{id: string, secret: string}  $code  The code.
     * @param  Person  $person  Who reads it.
     * @return ?array<string, mixed> The read's `price`; null where it gives none.
     */
    private function priceRead(array $code, Person $person): ?array
    {
        /** @var ?array<string, mixed> */
        return $this->callOperation('GET', '/api/v1/eventWalkInCodes/'.$code['id'].'?secret='.urlencode($code['secret']), headers: $this->signedIn(person: $person)[1])->assertStatus(200)->json('price');
    }

    /**
     * A guardian registers their child with a code, sending the amount given.
     *
     * @param  Person  $child  The child.
     * @param  Person  $guardian  The guardian, who pays.
     * @param  Event  $event  The event.
     * @param  array{id: string, secret: string}  $code  The code.
     * @param  ?array<string, mixed>  $shown  The amount sent as shown.
     * @return TestResponse<Response>
     */
    private function registerFor(Person $child, Person $guardian, Event $event, array $code, ?array $shown): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$child->public_id.'/eventRegistrations', ['eventId' => $event->public_id, 'walkInCode' => $code, 'expectedTotal' => $shown], [...$this->signedIn(person: $guardian)[1], 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);
    }

    /**
     * Make a press and hold its answer to the refusal of a price changed: its words and its total, what the
     * call would charge, nothing registered or charged, the code still open.
     *
     * @param  \Closure(): TestResponse<Response>  $press  The press, made once the charges are counted.
     * @param  Event  $event  The event.
     * @param  array{id: string, secret: string}  $code  The code.
     * @param  int  $total  What the call would charge, in minor units.
     */
    private function assertPriceChanged(\Closure $press, Event $event, array $code, int $total): void
    {
        $charges = $this->stored(Charge::class)->count();
        $response = $press();
        $this->answered($response, 409, 'the amount shown is not what would be charged');
        $this->assertSame('priceChanged', $response->json('error.code'));
        $this->assertSame('This costs $'.number_format($total / 100, 2).'. Check the amount and try again.', $response->json('error.message'));
        $this->assertSame(['amount' => $total, 'currency' => self::CURRENCY], ApiTestCase::withoutTags($response->json('error.total')));
        $this->work();
        $this->assertSame($charges, $this->stored(Charge::class)->count(), 'Nothing is charged.');
        $this->assertSame(0, $this->stored(Registration::class)->where('event_id', $event->id)->count(), 'Nobody is registered.');
        $this->assertSame('open', $this->statusOf($code), 'The code stays open.');
    }
}
