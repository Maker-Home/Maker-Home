<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Ledger\InvoiceLineType;
use App\Services\Pricing\PricingQuotes;
use App\Services\Pricing\TaxTable;
use App\Services\Purchases\PurchasePrices;
use App\Services\Purchases\Purchases;
use App\Support\Purchases\StartedPurchase;
use App\Support\Refusal;
use Database\Fixtures\PricingFixture;
use Database\Fixtures\PurchaseFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Pricing\ReleasesProcessesTogether;
use Tests\Support\Purchases\ConcurrentPurchaseClaim;

/**
 * A discount for the holders of an affiliation meeting a code's last use (docs/design.md
 * PAY-17, MEM-23): two purchases keep a code with one use left, and for one buyer the discount that
 * applies by itself takes more; their charges ordered together, each in a process of its own released
 * from a gate, the holder's claims nothing, since the code did not apply, so the other takes the last use
 * and neither is refused. An affiliation ended before the charge is ordered is AffiliationDiscountPurchaseTest's.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class AffiliationDiscountRacesTest extends PurchasesTestCase
{
    use ReleasesProcessesTogether;

    /**
     * The processes read the machine's clock, so the test stands at the machine's time.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(new \DateTimeImmutable);
        $this->app->instance(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        foreach ([Purchases::class, PurchasePrices::class, PurchaseFixture::class] as $prices) {
            $this->app->forgetInstance($prices);
        }
        $this->purchases = $this->app->make(PurchaseFixture::class);
        $table = $this->app->make(TaxTable::class);
        foreach (InvoiceLineType::cases() as $type) {
            $this->assertNotInstanceOf(Refusal::class, $table->putTypeInClass($type, null, null));
        }
    }

    public function test_a_holder_whose_discount_takes_more_claims_nothing_so_the_codes_last_use_goes_to_the_other_order(): void
    {
        $pricing = $this->app->make(PricingFixture::class);
        $type = $pricing->affiliationType();
        $pricing->affiliationDiscount($type, 500000);
        $code = $pricing->shareCode(100000, usesAllowed: 1);
        $holder = $this->people->person();
        $pricing->recordAffiliation($holder, $type, $this->people->person());
        $purchases = [$this->purchases->made([1000], $holder), $this->purchases->made([1000], $this->people->person())];
        foreach ($purchases as $started) {
            $this->startCheckout($started)->assertStatus(201);
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(PurchasePrices::class)->setCode($started->view->purchase, $code->code));
        }

        $gate = 'test.gate:affiliationClaim-'.bin2hex(random_bytes(4));
        $answers = $this->runTogether($gate, array_map(static fn (StartedPurchase $started): string => ConcurrentPurchaseClaim::command($started->view->purchase->public_id, $gate), $purchases));

        $this->assertSame(['claimed', 'claimed'], $answers);
        $this->assertSame([1, 0], [
            DB::table('discount_redemptions')->where('discount_code_id', $code->id)->whereNull('released_at')->count(),
            DB::table('discount_redemptions')->where('discount_code_id', $code->id)->where('order_reference', $purchases[0]->view->purchase->public_id)->count(),
        ]);
    }
}
