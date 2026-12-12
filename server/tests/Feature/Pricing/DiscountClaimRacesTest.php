<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Contracts\RandomSource;
use App\Models\People\Person;
use Database\Fixtures\PricingFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Pricing\ConcurrentDiscountClaim;
use Tests\Support\Pricing\ConcurrentDiscountCodeMaking;
use Tests\Support\Pricing\ReleasesProcessesTogether;

/**
 * Two requests on one discount code sent together (docs/design.md PAY-17; the plan's decision 11; the
 * DiscountRedemptions and DiscountCodes headers): each runs in a process of its own, released together
 * from a gate, so they truly meet. Of two orders that claim a code's last use, the lock on the code's row
 * lets one claim and refuses the other when it is ordered; of two requests that make one code, as a
 * double press sends, the named lock on the code lets one make it and answers the other that it is taken.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class DiscountClaimRacesTest extends PricingTestCase
{
    use ReleasesProcessesTogether;

    public function test_of_two_orders_sent_together_for_the_last_use_one_is_refused(): void
    {
        $code = $this->pricing->shareCode(usesAllowed: 1);
        $payers = [$this->people->person(), $this->people->person()];

        $gate = 'test.gate:discountClaim-'.bin2hex(random_bytes(4));
        $responses = $this->runTogether($gate, array_map(fn (Person $payer): string => ConcurrentDiscountClaim::command($code->code, $payer->public_id, 'sampleOrder'.$this->ids->next()->value, $this->fixture->day(0), $gate), $payers));

        sort($responses);
        $this->assertSame(['claimed', 'codeRefused'], $responses);
        $this->assertSame(1, DB::table('discount_redemptions')->where('discount_code_id', $code->id)->whereNull('released_at')->count());
    }

    public function test_of_two_requests_sent_together_to_make_one_code_one_makes_it_and_the_other_is_told_it_is_taken(): void
    {
        $code = PricingFixture::codeText($this->app->make(RandomSource::class));
        $gate = 'test.gate:discountCodeMaking-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [ConcurrentDiscountCodeMaking::command($code, $gate), ConcurrentDiscountCodeMaking::command(strtolower($code), $gate)]);

        sort($responses);
        $this->assertSame(['codeTaken', 'made'], $responses);
        $this->assertSame(1, DB::table('discount_codes')->where('code', $code)->count());
    }
}
