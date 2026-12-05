<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Pricing\TaxClass;
use App\Services\Billing\BillingAccounts;
use App\Services\Billing\BillingSchedule;
use App\Services\Ledger\LedgerReader;
use App\Services\Pricing\TaxTable;
use App\Support\Billing\BillingRun;
use App\Support\Refusal;
use Database\Fixtures\PricingFixture;

/**
 * A member's dues and an affiliation for a lower price (docs/design.md PAY-17, MEM-23): the next charge is today's
 * reading, priced as it would be charged today, so a payer who holds the affiliation sees the discount with its
 * words; on the billing day the term is priced again, by whether the payer holds the affiliation on that day,
 * so an affiliation that has run out by then leaves the plan's price. Dues are untaxed here; the class of the
 * type is put back after.
 */
final class AffiliationDiscountBillingTest extends BillingTestCase
{
    private PricingFixture $pricing;

    private ?TaxClass $termClass = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->forgetInstance(PricingFixture::class);
        $this->app->forgetInstance(PriceQuotes::class);
        foreach ([BillingAccounts::class, BillingSchedule::class] as $prices) {
            $this->app->forgetInstance($prices);
        }
        $this->pricing = $this->app->make(PricingFixture::class);
        $this->termClass = $this->app->make(TaxTable::class)->typeClasses()[InvoiceLineType::MembershipTerm->value] ?? null;
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(TaxTable::class)->putTypeInClass(InvoiceLineType::MembershipTerm, null, null));
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(TaxTable::class)->putTypeInClass(InvoiceLineType::MembershipTerm, $this->termClass, $this->termClass?->taxed === true ? PricingFixture::ADVICE : null));
        parent::tearDown();
    }

    public function test_a_holder_sees_the_discount_on_the_next_charge_and_is_charged_it_on_the_billing_day(): void
    {
        $today = $this->billingToday();
        $type = $this->pricing->affiliationType();
        $this->pricing->affiliationDiscount($type, 200000);
        [$payer, $as] = $this->signedIn(person: $this->payer());
        $this->pricing->recordAffiliation($payer, $type, $this->payer());
        $this->paidMembership($payer, $this->planOf(price: 2500), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));

        $charge = $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/account', headers: $as)->assertStatus(200)->json('nextCharge');
        $this->assertIsArray($charge);
        $this->assertSame([-500, 'Student price'], [$charge['lines'][0]['priceChanges'][0]['amount']['amount'] ?? null, $charge['lines'][0]['priceChanges'][0]['reason'] ?? null]);

        $run = $this->bill($payer, $today);
        $this->assertInstanceOf(BillingRun::class, $run);
        $this->assertSame(2000, $this->app->make(LedgerReader::class)->view($run->invoice)->total());
    }

    public function test_an_affiliation_run_out_before_the_billing_day_leaves_the_plans_price(): void
    {
        $today = $this->billingToday();
        $type = $this->pricing->affiliationType();
        $this->pricing->affiliationDiscount($type, 200000);
        $payer = $this->payer();
        $this->pricing->recordAffiliation($payer, $type, $this->payer(), MembershipTermDays::after($today, -2));
        $this->paidMembership($payer, $this->planOf(price: 2500), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));

        $run = $this->bill($payer, $today);

        $this->assertInstanceOf(BillingRun::class, $run);
        $this->assertSame(2500, $this->app->make(LedgerReader::class)->view($run->invoice)->total());
    }
}
