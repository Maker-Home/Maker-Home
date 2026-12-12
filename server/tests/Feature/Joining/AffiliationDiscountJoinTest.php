<?php

declare(strict_types=1);

namespace Tests\Feature\Joining;

use Database\Fixtures\PricingFixture;

/**
 * Joining as a holder of an affiliation (docs/design.md PAY-17, MEM-23): the first term is priced for the person
 * who pays it, so a holder signed in joins at the holder's price, with the discount's words on the line;
 * a typed code that takes more off applies in its place, never both, and one that takes less leaves the
 * holder's price.
 */
final class AffiliationDiscountJoinTest extends JoiningTestCase
{
    public function test_a_holder_joins_at_the_holders_price_and_the_better_of_a_code_and_it_applies(): void
    {
        $pricing = $this->app->make(PricingFixture::class);
        $type = $pricing->affiliationType();
        $pricing->affiliationDiscount($type, 200000);
        [$holder, $headers] = $this->signedIn();
        [$recorder] = $this->signedIn();
        $pricing->recordAffiliation($holder, $type, $recorder);
        $plan = $this->fixture->plan();
        $smaller = $pricing->shareCode(100000);
        $bigger = $pricing->shareCode(500000);

        $started = $this->join($plan, [], $headers)->assertStatus(201)
            ->assertJsonPath('purchase.price.lines.0.adjustments.0.reason', 'Student price')
            ->assertJsonPath('purchase.price.lines.0.adjustments.0.amount.amount', -intdiv($plan->price()->amount, 5));
        $path = '/api/v1/purchases/'.$started->json('purchase.id').'/discountCode';
        $secret = (string) $started->json('secret');

        $this->callOperationFromRead('PUT', $path, ['secret' => $secret, 'code' => $smaller->code])->assertStatus(200)
            ->assertJsonPath('price.lines.0.adjustments.0.reason', 'Student price');
        $response = $this->callOperationFromRead('PUT', $path, ['secret' => $secret, 'code' => $bigger->code])->assertStatus(200)
            ->assertJsonPath('price.lines.0.adjustments.0.reason', 'A sample discount');
        $this->assertCount(1, (array) $response->json('price.lines.0.adjustments'), 'Never both.');
        $this->assertSame(-intdiv($plan->price()->amount, 2), $response->json('price.lines.0.adjustments.0.amount.amount'));
    }
}
