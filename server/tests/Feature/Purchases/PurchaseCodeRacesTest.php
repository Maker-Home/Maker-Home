<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Contracts\Pricing\PriceQuotes;
use App\Services\Pricing\PricingQuotes;
use App\Services\Purchases\PurchasePrices;
use App\Support\Purchases\StartedPurchase;
use App\Support\Refusal;
use Database\Fixtures\PricingFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Pricing\ReleasesProcessesTogether;
use Tests\Support\Purchases\ConcurrentPurchaseClaim;

/**
 * Two purchases that want a discount code's last use, their charges ordered together (docs/design.md
 * PAY-17, R622): each claims in a process of its own, released together from a gate, so they truly meet.
 * Each has a checkout that can still be paid, so each claim counts. The lock on the code's row lets one
 * claim and refuses the other, so nothing is charged for it.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class PurchaseCodeRacesTest extends PurchasesTestCase
{
    use ReleasesProcessesTogether;

    /**
     * The processes the claims are made in read the machine's clock, so the test stands at the machine's
     * time and not in the window of the checkout guard's of its own the base gives it.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(new \DateTimeImmutable);
    }

    public function test_of_two_purchases_ordered_together_for_a_codes_last_use_one_is_refused(): void
    {
        $this->app->instance(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        $code = $this->app->make(PricingFixture::class)->shareCode(usesAllowed: 1);
        $purchases = [$this->purchases->made([1000]), $this->purchases->made([1000])];
        foreach ($purchases as $started) {
            // A checkout of each that can still be paid, begun before the code, so each claim would count.
            $this->startCheckout($started)->assertStatus(201);
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(PurchasePrices::class)->setCode($started->view->purchase, $code->code));
        }

        $gate = 'test.gate:purchaseClaim-'.bin2hex(random_bytes(4));
        $answers = $this->runTogether($gate, array_map(static fn (StartedPurchase $started): string => ConcurrentPurchaseClaim::command($started->view->purchase->public_id, $gate), $purchases));

        sort($answers);
        $this->assertSame(['claimed', 'codeRefused'], $answers);
        $this->assertSame(1, DB::table('discount_redemptions')->where('discount_code_id', $code->id)->whereNull('released_at')->count());
    }
}
