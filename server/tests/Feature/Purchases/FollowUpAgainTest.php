<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Jobs\Payments\SettlePendingCharges;
use App\Jobs\Payments\TellChargeFollowUp;
use App\Models\Ledger\Payment;
use App\Models\Payments\Charge;
use App\Services\Payments\ChargeSettling;
use App\Services\Payments\ChargeWorker;
use Illuminate\Support\Facades\DB;

/**
 * What follows a payment is tried again (docs/design.md PAY-16, PAY-21): a follow-up that throws after a
 * charge succeeded keeps the payment and is told by a job, once, under the charge's lock; the settling job
 * pushes that job for a charge settled long ago whose follow-up is not told; and the tries wait 60 seconds
 * and then twice as long each time.
 */
final class FollowUpAgainTest extends PurchasesTestCase
{
    public function test_a_follow_up_that_throws_once_still_sends_one_confirmation(): void
    {
        $started = $this->purchases->made([1800]);
        $this->type->placedThrowsTimes = 1;

        [$id] = $this->pay($started);

        $charge = $this->stored(Charge::class)->where('public_id', $this->checkoutOf($id)->charge_reference)->sole();
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', $charge->public_id)->count(), 'The payment is kept.');
        $this->assertSame(1, $this->type->placedTold, 'Told once, by the job that tried again.');
        $this->assertNotNull($charge->follow_up_told_at);
        $this->assertFalse($this->app->make(ChargeWorker::class)->tellAgain($charge->public_id), 'Told once only.');
        $this->assertSame(1, $this->type->placedTold);
    }

    public function test_the_settling_job_pushes_a_follow_up_not_told_long_after_its_charge_was_settled(): void
    {
        $started = $this->purchases->made([1800]);
        $this->type->placedThrowsTimes = 2;
        $this->pay($started);
        $this->assertSame(0, $this->type->placedTold, 'It threw where the charge succeeded, and again on the job\'s first try.');
        $charge = $this->stored(Charge::class)->where('person_id', $this->stand($started)->buyer_person_id)->sole();
        $this->assertNull($charge->follow_up_told_at);

        $this->app->call([new SettlePendingCharges, 'handle']);
        $this->assertSame(0, $this->pushedFor($charge), 'Not while the charge was settled only now.');
        $this->travel(ChargeSettling::FOLLOW_UP_AFTER_SECONDS + 1)->seconds();
        $this->app->call([new SettlePendingCharges, 'handle']);
        $this->assertSame(1, $this->pushedFor($charge));
        $this->work();

        $this->assertSame(1, $this->type->placedTold, 'Told where no telling is recorded.');
        $this->assertNotNull($this->stored(Charge::class)->whereKey($charge->id)->sole()->follow_up_told_at);
    }

    public function test_the_tries_wait_a_minute_and_then_twice_as_long_each_time(): void
    {
        $this->assertSame([60, 120, 240, 480], array_map(static fn (int $tried): int => TellChargeFollowUp::waitAfter($tried), [1, 2, 3, 4]));
        $this->assertSame(5, (new TellChargeFollowUp('anyCharge'))->tries());
    }

    /**
     * How many jobs that tell a charge's follow-up again wait for it.
     *
     * @param  Charge  $charge  The charge.
     */
    private function pushedFor(Charge $charge): int
    {
        return DB::table('jobs')->where('payload', 'like', '%TellChargeFollowUp%')->where('payload', 'like', '%'.$charge->public_id.'%')->count();
    }
}
