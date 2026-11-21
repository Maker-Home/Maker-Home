<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Pricing\ClaimingOrderType;
use App\Models\Memberships\Plan;
use App\Services\Memberships\PlanService;
use App\Services\Pricing\DiscountRedemptions;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Memberships\PlanChange;
use App\Support\Pricing\ClaimingOrder;
use App\Support\Pricing\QuotableThings;
use App\Support\Pricing\QuoteAsk;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\RateLimits\GuessesCountedOnce;

/**
 * The public operation quotePrice (docs/design.md PAY-17, PAY-68, PAY-70, SEC-7): the price of a plan the
 * public can buy, as it would be invoiced today, with its discount and its taxes by name; a code that
 * cannot be used is one answer whatever the reason, written as a refused credential against the caller's
 * address and counted once, as a failure of its class; a signed-in caller is priced as the payer; several things in `items` are priced
 * together as one invoice is; nothing is written.
 */
final class QuotePriceTest extends PricingTestCase
{
    use GuessesCountedOnce;

    public function test_a_plan_is_priced_for_anyone_with_its_term_discount_and_taxes(): void
    {
        $plan = $this->fixture->plan();
        $this->pricing->taxClass(['Sales tax' => 75000], [InvoiceLineType::MembershipTerm]);
        $code = $this->pricing->shareCode(100000, InvoiceLineType::MembershipTerm);

        $response = $this->callOperationFromRead('POST', '/api/v1/priceQuotes', ['type' => 'membershipTerm', 'thingId' => $plan->public_id, 'code' => strtolower($code->code)]);

        $response->assertStatus(200);
        $this->assertSame(['lines', 'beforeTax', 'tax', 'total', 'creditApplied', 'amountDue'], array_keys((array) $response->json()));
        $response->assertJsonPath('lines.0.type', 'membershipTerm')->assertJsonPath('lines.0.forId', $plan->public_id)->assertJsonPath('lines.0.words', $plan->name)
            ->assertJsonPath('lines.0.listPrice', ['amount' => 2500, 'currency' => 'USD'])
            ->assertJsonPath('lines.0.adjustments', [['amount' => ['amount' => -250, 'currency' => 'USD'], 'reason' => 'A sample discount']])
            ->assertJsonPath('lines.0.beforeTax.amount', 2250)
            ->assertJsonPath('lines.0.taxes', [['name' => 'Sales tax', 'rateMillionths' => 75000, 'amount' => ['amount' => 169, 'currency' => 'USD']]])
            ->assertJsonPath('beforeTax.amount', 2250)->assertJsonPath('tax.amount', 169)->assertJsonPath('total.amount', 2419);
        $this->callOperationFromRead('POST', '/api/v1/priceQuotes', ['type' => 'membershipTerm', 'thingId' => $plan->public_id])->assertStatus(200)
            ->assertJsonPath('lines.0.adjustments', [])->assertJsonPath('total.amount', 2500 + 188);
    }

    public function test_several_things_are_priced_together_and_share_an_amount_off_as_one_invoice_does(): void
    {
        $small = $this->fixture->plan();
        $large = $this->fixture->plan(2);
        $code = $this->pricing->amountCode(new Money(1000, 'USD'));

        $together = $this->callOperationFromRead('POST', '/api/v1/priceQuotes', ['items' => [['type' => 'membershipTerm', 'thingId' => $small->public_id], ['type' => 'membershipTerm', 'thingId' => $large->public_id]], 'code' => $code->code])
            ->assertStatus(200)->assertJsonCount(2, 'lines')
            ->assertJsonPath('lines.0.adjustments.0.amount.amount', -333)->assertJsonPath('lines.1.adjustments.0.amount.amount', -667)
            ->assertJsonPath('beforeTax.amount', 6500);
        $alone = $this->callOperationFromRead('POST', '/api/v1/priceQuotes', ['type' => 'membershipTerm', 'thingId' => $small->public_id, 'code' => $code->code])->assertStatus(200);
        $this->assertSame(1500, $alone->json('beforeTax.amount'), 'Alone, the one line takes the whole amount off.');
        $things = $this->app->make(QuotableThings::class);
        $first = $things->find(InvoiceLineType::MembershipTerm, new QuoteAsk($small->public_id, null, $this->fixture->day(0)));
        $second = $things->find(InvoiceLineType::MembershipTerm, new QuoteAsk($large->public_id, null, $this->fixture->day(0)));
        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $invoiced = $this->app->make(PriceQuotes::class)->quote(new PriceRequest([$first, $second], $this->fixture->day(0), null, $code->code));
        $this->assertIsArray($invoiced);
        $this->assertSame(array_map(static fn (PricedLine $line): int => $line->total()->amount, $invoiced), [$together->json('lines.0.total.amount'), $together->json('lines.1.total.amount')], 'The quote is the price the invoice of the same things charges.');

        $this->callOperationFromRead('POST', '/api/v1/priceQuotes', ['items' => [['type' => 'membershipTerm', 'thingId' => $small->public_id, 'quantity' => 2]], 'code' => $code->code])
            ->assertStatus(200)->assertJsonCount(2, 'lines')->assertJsonPath('lines.0.adjustments.0.amount.amount', -500)->assertJsonPath('lines.1.adjustments.0.amount.amount', -500)
            ->assertJsonPath('beforeTax.amount', 4000);
    }

    public function test_items_are_sent_in_place_of_one_thing_and_hold_at_most_twenty_five_lines(): void
    {
        $plan = $this->fixture->plan();
        $item = ['type' => 'membershipTerm', 'thingId' => $plan->public_id];

        $this->callOperationFromRead('POST', '/api/v1/priceQuotes', ['items' => [$item], 'type' => 'membershipTerm'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['items']]]);
        $this->callOperationFromRead('POST', '/api/v1/priceQuotes', ['items' => []])->assertStatus(400);
        $this->callOperationFromRead('POST', '/api/v1/priceQuotes', ['items' => [[...$item, 'quantity' => 20], [...$item, 'quantity' => 6]]])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['items']]]);
        $this->callOperationFromRead('POST', '/api/v1/priceQuotes', ['items' => [[...$item, 'quantity' => 20], [...$item, 'quantity' => 5]]])->assertStatus(200)->assertJsonCount(25, 'lines');
        $this->callOperationFromRead('POST', '/api/v1/priceQuotes', ['items' => [[...$item, 'extra' => 1]]])->assertStatus(400);
        $this->callOperationFromRead('POST', '/api/v1/priceQuotes', ['items' => [$item, ['type' => 'membershipTerm', 'thingId' => $this->unknownId()->value]]])->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['items.1.thingId']]]);
    }

    public function test_quoting_writes_nothing_and_claims_no_use(): void
    {
        $plan = $this->fixture->plan();
        $code = $this->pricing->shareCode(usesAllowed: 1);
        $entries = $this->auditEntries();

        $this->callOperationFromRead('POST', '/api/v1/priceQuotes', ['type' => 'membershipTerm', 'thingId' => $plan->public_id, 'code' => $code->code])->assertStatus(200);
        $this->callOperationFromRead('POST', '/api/v1/priceQuotes', ['type' => 'membershipTerm', 'thingId' => $plan->public_id, 'code' => $code->code])->assertStatus(200);

        $this->assertSame($entries, $this->auditEntries());
        $this->assertSame(0, DB::table('discount_redemptions')->where('discount_code_id', $code->id)->count());
    }

    public function test_a_plan_the_public_cannot_buy_and_an_unknown_one_are_one_answer(): void
    {
        $hidden = $this->fixture->plan();
        $this->assertInstanceOf(Plan::class, $this->app->make(PlanService::class)->change($hidden, new PlanChange(publicCanBuy: false)));

        $refused = $this->callOperationFromRead('POST', '/api/v1/priceQuotes', ['type' => 'membershipTerm', 'thingId' => $hidden->public_id])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $unknown = $this->callOperationFromRead('POST', '/api/v1/priceQuotes', ['type' => 'membershipTerm', 'thingId' => $this->unknownId()->value])->assertStatus(422);
        $this->assertSame($refused->getContent(), $unknown->getContent());
        $this->callOperationFromRead('POST', '/api/v1/priceQuotes', ['type' => 'classSeat', 'thingId' => $hidden->public_id])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('POST', '/api/v1/priceQuotes', ['type' => 'membershipTerm', 'thingId' => $hidden->public_id, 'amount' => ['amount' => 1, 'currency' => 'USD']])->assertStatus(422);
    }

    public function test_a_refused_code_is_one_answer_written_once_and_counted_once_as_a_failure(): void
    {
        $plan = $this->fixture->plan();
        $usedUp = $this->pricing->shareCode(usesAllowed: 1);
        $claimed = DB::transaction(fn (): object => $this->app->make(DiscountRedemptions::class)->claim($usedUp->code, $this->people->person(), new ClaimingOrder(ClaimingOrderType::EventRegistration, 'sampleOrder'.$this->ids->next()->value), $this->fixture->day(0)));
        $this->assertNotInstanceOf(Refusal::class, $claimed);
        $body = ['type' => 'membershipTerm', 'thingId' => $plan->public_id];

        $unknown = $this->callOperationFromRead('POST', '/api/v1/priceQuotes', [...$body, 'code' => 'NO-SUCH-CODE'])->assertStatus(422)->assertJsonPath('error.code', 'codeRefused');
        $used = $this->callOperationFromRead('POST', '/api/v1/priceQuotes', [...$body, 'code' => $usedUp->code])->assertStatus(422)->assertJsonPath('error.code', 'codeRefused');
        $this->assertSame($unknown->getContent(), $used->getContent(), 'A stranger learns nothing of which.');

        $right = $this->pricing->shareCode()->code;
        $address = $this->countGuessesOf(RateLimitClass::PublicWriting);
        $this->assertEachGuessCountedOnce(
            $address,
            fn (): TestResponse => $this->callOperationFromRead('POST', '/api/v1/priceQuotes', [...$body, 'code' => 'ANOTHER-GUESS']),
            [422, 'codeRefused'],
            fn (): TestResponse => $this->callOperationFromRead('POST', '/api/v1/priceQuotes', [...$body, 'code' => $right]),
            200,
            'ANOTHER-GUESS',
        );
    }

    public function test_a_refused_code_is_written_as_a_guess_by_the_one_rule_every_operation_that_takes_a_code_follows(): void
    {
        $body = ['type' => 'membershipTerm', 'thingId' => $this->fixture->plan()->public_id];
        $address = $this->countGuessesOf(RateLimitClass::PublicWriting);

        $this->assertCodesRecordedByTheOneRule(
            $address,
            fn (string $code): TestResponse => $this->callOperationFromRead('POST', '/api/v1/priceQuotes', [...$body, 'code' => $code]),
            ['NO-SUCH-CODE', $this->pricing->endedCode($this->fixture->day(-20), $this->fixture->day(-10))->code, $this->pricing->shareCode(forPersonId: $this->people->person()->public_id)->code],
            $this->pricing->shareCode(type: InvoiceLineType::PlanChangeCharge)->code,
        );
    }

    public function test_a_signed_in_caller_is_priced_as_the_payer_of_a_code_for_one_person(): void
    {
        $plan = $this->fixture->plan();
        [$member, $as] = $this->signedIn();
        $code = $this->pricing->shareCode(forPersonId: $member->public_id);
        $body = ['type' => 'membershipTerm', 'thingId' => $plan->public_id, 'code' => $code->code];

        $this->callOperationFromRead('POST', '/api/v1/priceQuotes', $body, $as)->assertStatus(200)->assertJsonPath('lines.0.beforeTax.amount', 1875);
        $this->callOperationFromRead('POST', '/api/v1/priceQuotes', $body)->assertStatus(422)->assertJsonPath('error.code', 'codeRefused');
    }

    public function test_an_undeclared_field_and_a_type_not_in_the_catalogue_are_refused(): void
    {
        $plan = $this->fixture->plan();

        $this->callOperationFromRead('POST', '/api/v1/priceQuotes', ['type' => 'membershipTerm', 'thingId' => $plan->public_id, 'payerEmail' => 'payer@example.org'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['payerEmail']]]);
        $this->callOperationFromRead('POST', '/api/v1/priceQuotes', ['type' => 'sampleUnknownType', 'thingId' => $plan->public_id])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['type']]]);
        $this->callOperationFromRead('POST', '/api/v1/priceQuotes', ['thingId' => $plan->public_id])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['type']]]);
    }
}
