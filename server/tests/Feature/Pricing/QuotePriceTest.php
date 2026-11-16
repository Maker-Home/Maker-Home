<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Pricing\ClaimingOrderType;
use App\Models\Memberships\Plan;
use App\Services\Memberships\PlanService;
use App\Services\Pricing\DiscountRedemptions;
use App\Support\Memberships\PlanChange;
use App\Support\Pricing\ClaimingOrder;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * The public operation quotePrice (docs/design.md PAY-17, PAY-68, PAY-70, SEC-7): the price of a plan the
 * public can buy, as it would be invoiced today, with its discount and its taxes by name; a code that
 * cannot be used is one answer whatever the reason, counted against the caller's address as a wrong
 * guess and limited; a signed-in caller is priced as the payer; nothing is written.
 */
final class QuotePriceTest extends PricingTestCase
{
    public function test_a_plan_is_priced_for_anyone_with_its_term_discount_and_taxes(): void
    {
        $plan = $this->fixture->plan();
        $this->pricing->taxClass(['Sales tax' => 75000], [InvoiceLineType::MembershipTerm]);
        $code = $this->pricing->shareCode(100000, InvoiceLineType::MembershipTerm);

        $response = $this->callOperation('POST', '/api/v1/priceQuotes', ['type' => 'membershipTerm', 'thingId' => $plan->public_id, 'code' => strtolower($code->code)]);

        $response->assertStatus(200);
        $this->assertSame(['lines', 'beforeTax', 'tax', 'total'], array_keys((array) $response->json()));
        $response->assertJsonPath('lines.0.type', 'membershipTerm')->assertJsonPath('lines.0.forId', $plan->public_id)->assertJsonPath('lines.0.words', $plan->name)
            ->assertJsonPath('lines.0.listPrice', ['amount' => 2500, 'currency' => 'USD'])
            ->assertJsonPath('lines.0.adjustments', [['amount' => ['amount' => -250, 'currency' => 'USD'], 'reason' => 'A sample discount']])
            ->assertJsonPath('lines.0.beforeTax.amount', 2250)
            ->assertJsonPath('lines.0.taxes', [['name' => 'Sales tax', 'rateMillionths' => 75000, 'amount' => ['amount' => 169, 'currency' => 'USD']]])
            ->assertJsonPath('beforeTax.amount', 2250)->assertJsonPath('tax.amount', 169)->assertJsonPath('total.amount', 2419);
        $this->callOperation('POST', '/api/v1/priceQuotes', ['type' => 'membershipTerm', 'thingId' => $plan->public_id])->assertStatus(200)
            ->assertJsonPath('lines.0.adjustments', [])->assertJsonPath('total.amount', 2500 + 188);
    }

    public function test_quoting_writes_nothing_and_claims_no_use(): void
    {
        $plan = $this->fixture->plan();
        $code = $this->pricing->shareCode(usesAllowed: 1);
        $entries = $this->auditEntries();

        $this->callOperation('POST', '/api/v1/priceQuotes', ['type' => 'membershipTerm', 'thingId' => $plan->public_id, 'code' => $code->code])->assertStatus(200);
        $this->callOperation('POST', '/api/v1/priceQuotes', ['type' => 'membershipTerm', 'thingId' => $plan->public_id, 'code' => $code->code])->assertStatus(200);

        $this->assertSame($entries, $this->auditEntries());
        $this->assertSame(0, DB::table('discount_redemptions')->where('discount_code_id', $code->id)->count());
    }

    public function test_a_plan_the_public_cannot_buy_and_an_unknown_one_are_one_answer(): void
    {
        $hidden = $this->fixture->plan();
        $this->assertInstanceOf(Plan::class, $this->app->make(PlanService::class)->change($hidden, new PlanChange(publicCanBuy: false)));

        $refused = $this->callOperation('POST', '/api/v1/priceQuotes', ['type' => 'membershipTerm', 'thingId' => $hidden->public_id])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $unknown = $this->callOperation('POST', '/api/v1/priceQuotes', ['type' => 'membershipTerm', 'thingId' => $this->unknownId()->value])->assertStatus(422);
        $this->assertSame($refused->getContent(), $unknown->getContent());
        $this->callOperation('POST', '/api/v1/priceQuotes', ['type' => 'classSeat', 'thingId' => $hidden->public_id])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', '/api/v1/priceQuotes', ['type' => 'membershipTerm', 'thingId' => $hidden->public_id, 'amount' => ['amount' => 1, 'currency' => 'USD']])->assertStatus(422);
    }

    public function test_a_refused_code_is_one_answer_counted_as_a_wrong_guess_and_limited(): void
    {
        $this->settings->set(RateLimitSettings::BAD_CREDENTIAL_PER_MINUTE, 2);
        $this->travelTo(now()->startOfMinute()->addSeconds(5));
        $plan = $this->fixture->plan();
        $usedUp = $this->pricing->shareCode(usesAllowed: 1);
        $claimed = DB::transaction(fn (): object => $this->app->make(DiscountRedemptions::class)->claim($usedUp->code, $this->people->person(), new ClaimingOrder(ClaimingOrderType::Charge, 'sampleCharge'.$this->ids->next()->value), $this->fixture->day(0)));
        $this->assertNotInstanceOf(Refusal::class, $claimed);
        $body = ['type' => 'membershipTerm', 'thingId' => $plan->public_id];

        $unknown = $this->callOperation('POST', '/api/v1/priceQuotes', [...$body, 'code' => 'NO-SUCH-CODE'])->assertStatus(422)->assertJsonPath('error.code', 'codeRefused');
        $used = $this->callOperation('POST', '/api/v1/priceQuotes', [...$body, 'code' => $usedUp->code])->assertStatus(422)->assertJsonPath('error.code', 'codeRefused');
        $this->assertSame($unknown->getContent(), $used->getContent(), 'A stranger learns nothing of which.');

        $this->callOperation('POST', '/api/v1/priceQuotes', [...$body, 'code' => 'ANOTHER-GUESS'])->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $over = $this->callOperation('POST', '/api/v1/priceQuotes', [...$body, 'code' => $this->pricing->shareCode()->code])->assertStatus(429);
        $this->assertGreaterThan(0, (int) $over->headers->get('Retry-After'));
        $this->callOperation('POST', '/api/v1/priceQuotes', $body)->assertStatus(200);

        $this->travelTo(now()->addMinutes(2));
        $this->callOperation('POST', '/api/v1/priceQuotes', [...$body, 'code' => $this->pricing->shareCode()->code])->assertStatus(200);
    }

    public function test_a_signed_in_caller_is_priced_as_the_payer_of_a_code_for_one_person(): void
    {
        $plan = $this->fixture->plan();
        [$member, $as] = $this->signedIn();
        $code = $this->pricing->shareCode(forPersonId: $member->public_id);
        $body = ['type' => 'membershipTerm', 'thingId' => $plan->public_id, 'code' => $code->code];

        $this->callOperation('POST', '/api/v1/priceQuotes', $body, $as)->assertStatus(200)->assertJsonPath('lines.0.beforeTax.amount', 1875);
        $this->callOperation('POST', '/api/v1/priceQuotes', $body)->assertStatus(422)->assertJsonPath('error.code', 'codeRefused');
    }

    public function test_an_undeclared_field_and_a_type_not_in_the_catalogue_are_refused(): void
    {
        $plan = $this->fixture->plan();

        $this->callOperation('POST', '/api/v1/priceQuotes', ['type' => 'membershipTerm', 'thingId' => $plan->public_id, 'payerEmail' => 'payer@example.org'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['payerEmail']]]);
        $this->callOperation('POST', '/api/v1/priceQuotes', ['type' => 'sampleUnknownType', 'thingId' => $plan->public_id])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['type']]]);
        $this->callOperation('POST', '/api/v1/priceQuotes', ['thingId' => $plan->public_id])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['type']]]);
    }
}
