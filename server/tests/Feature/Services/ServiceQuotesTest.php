<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\Ledger\InvoiceLineKind;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Services\ServiceTakenBy;
use App\Services\Services\ServiceQuotes;
use App\Services\Services\Services;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\Memberships\Money;
use App\Support\Pricing\QuoteAsk;
use App\Support\Services\ServiceChange;
use App\Support\Services\ServiceTermPrice;

/**
 * A term of an extra service as a thing anyone may ask the price of (docs/design.md SVC-1, SVC-3, PAY-17,
 * PAY-67): priced at the term's price for one term from the day asked, its line in the service's own tax
 * class where it has one, and nothing answered for what a member cannot take by themselves.
 */
final class ServiceQuotesTest extends ServicesTestCase
{
    public function test_a_services_own_tax_class_reaches_its_quoted_line(): void
    {
        $class = $this->pricing->taxClass(['Sales tax' => 75000]);
        $this->pricing->taxClass(['Other tax' => 10000], [InvoiceLineKind::ServiceTerm]);
        $service = $this->services->service(yearly: 6000, taxClassKey: $class->key);
        $term = $this->services->term($service, PlanTerm::Yearly);

        $response = $this->callOperation('POST', '/api/v1/priceQuotes', ['kind' => 'serviceTerm', 'thingId' => $term->public_id]);

        $response->assertStatus(200)->assertJsonPath('lines.0.kind', 'serviceTerm')->assertJsonPath('lines.0.forId', $term->public_id)
            ->assertJsonPath('lines.0.words', $service->name.', by the year')->assertJsonPath('lines.0.listPrice', ['amount' => 6000, 'currency' => 'USD'])
            ->assertJsonPath('lines.0.taxes', [['name' => 'Sales tax', 'rateMillionths' => 75000, 'amount' => ['amount' => 450, 'currency' => 'USD']]])
            ->assertJsonPath('total.amount', 6450);
    }

    public function test_a_service_with_no_class_of_its_own_is_taxed_in_the_class_of_its_kind(): void
    {
        $this->pricing->taxClass(['Kind tax' => 50000], [InvoiceLineKind::ServiceTerm]);
        $service = $this->services->service(yearly: 6000, monthly: 600);
        $term = $this->services->term($service, PlanTerm::Monthly);

        $this->callOperation('POST', '/api/v1/priceQuotes', ['kind' => 'serviceTerm', 'thingId' => $term->public_id])->assertStatus(200)
            ->assertJsonPath('lines.0.words', $service->name.', by the month')->assertJsonPath('lines.0.taxes.0.name', 'Kind tax')->assertJsonPath('total.amount', 630);
    }

    public function test_a_term_is_priced_for_one_term_from_the_day_asked(): void
    {
        $service = $this->services->service(yearly: 6000, monthly: 600);
        $term = $this->services->term($service, PlanTerm::Monthly);

        $day = $this->fixture->day(3);
        $month = new Term(new BillingDay($day), PlanTerm::Monthly, $day);

        $item = $this->app->make(ServiceQuotes::class)->dueItem(new QuoteAsk($term->public_id, null, $day));

        $this->assertNotNull($item);
        $this->assertSame([InvoiceLineKind::ServiceTerm, 600, $day, $month->lastDay, null], [$item->kind, $item->amount->amount, $item->term?->startsOn, $item->term?->endsOn, $item->taxClassKey]);
        $this->assertGreaterThan($this->fixture->day(29), $month->lastDay);
        $this->assertNull($this->app->make(ServiceQuotes::class)->dueItem(new QuoteAsk($term->public_id, new Money(600, 'USD'), $day)), 'A service\'s price is never chosen.');
    }

    public function test_what_a_member_cannot_take_by_themselves_is_not_priced(): void
    {
        $services = $this->app->make(Services::class);
        $assigned = $this->services->service(takenBy: ServiceTakenBy::AdminsAssign);
        $withdrawn = $this->services->service();
        $services->change($withdrawn, new ServiceChange(offered: false));
        $takenOff = $this->services->service(monthly: 600);
        $monthly = $this->services->term($takenOff, PlanTerm::Monthly);
        $services->change($takenOff, new ServiceChange(terms: [new ServiceTermPrice(PlanTerm::Yearly, new Money(6000, 'USD'))]));

        foreach ([$this->services->term($assigned, PlanTerm::Yearly)->public_id, $this->services->term($withdrawn, PlanTerm::Yearly)->public_id, $monthly->public_id, $withdrawn->public_id] as $thingId) {
            $this->callOperation('POST', '/api/v1/priceQuotes', ['kind' => 'serviceTerm', 'thingId' => $thingId])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        }
        $this->callOperation('POST', '/api/v1/priceQuotes', ['kind' => 'serviceTerm', 'thingId' => $this->services->term($takenOff, PlanTerm::Yearly)->public_id])->assertStatus(200);
    }
}
