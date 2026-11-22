<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Enums\Billing\BillingRunOutcome;
use App\Models\People\Person;
use App\Support\Billing\BillingRun;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Integrations\ConcurrentPluginHold;

/**
 * A renewal's charge and Disable of the saved method's plugin, sent at one moment (docs/design.md INT-15,
 * PAY-16): the billing run reads the plugin's row under a shared lock once it holds the payment-methods
 * lock, before any row, and Disable locks it for update before its checks. A run that comes first holds
 * Disable, which then counts the charge and is refused. Two writes that hold the plugin at once do not wait
 * on each other. The Disable runs in a process of its own. A Disable that comes first is refused before it
 * holds anything, by the saved method the renewal would charge, so that crossing has no test of its own.
 * Where the run comes first, the saved method and the charge's own row that names the plugin would hold
 * and refuse Disable whatever the shared lock did, so this class shows the outcome and does not hold the
 * shared lock by itself: the refund's and the checkout's races tests do.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class RenewalChargePluginRacesTest extends BillingTestCase
{
    public function test_a_disable_sent_while_a_renewal_is_charged_waits_and_is_refused(): void
    {
        [$payer, $today] = $this->due();
        DB::beginTransaction();
        try {
            $run = $this->bill($payer, $today);
            $this->assertInstanceOf(BillingRun::class, $run);
            $this->assertSame(BillingRunOutcome::Charged, $run->outcome);
            $disable = new ConcurrentPluginHold(['work' => 'disable', 'folders' => [$this->folders->root], 'pluginId' => $this->plugin->id->value]);
            $waited = ConcurrentPluginHold::waitsOnALock(DB::connection(), $disable->ready());
            DB::commit();
            [$said, $errors, $exit] = $disable->finish();
        } finally {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }

        $this->assertTrue($waited, 'Disable waited for the renewal.');
        $this->assertSame([0, ''], [$exit, $errors]);
        $this->assertSame("stillDependedOn\nThe {$this->plugin->name()} plugin cannot be disabled yet: It keeps 1 saved payment methods; those members save one at another company first. It has 1 charges not yet settled; disable it once they are settled.", $said);
        DB::table('jobs')->where('queue', $this->queue)->delete();
    }

    public function test_two_holds_of_the_plugin_at_once_do_not_wait_on_each_other(): void
    {
        [$payer, $today] = $this->due();
        $hold = new ConcurrentPluginHold(['work' => 'hold', 'folders' => [$this->folders->root], 'pluginId' => $this->plugin->id->value]);
        $hold->ready();
        $this->assertSame("on\n", $hold->line());

        $run = $this->bill($payer, $today);

        $hold->release();
        [$said, $errors, $exit] = $hold->finish();
        $this->assertSame([0, '', 'released'], [$exit, $errors, $said], 'The renewal did not wait for the other hold.');
        $this->assertInstanceOf(BillingRun::class, $run);
        $this->assertSame(BillingRunOutcome::Charged, $run->outcome);
        DB::table('jobs')->where('queue', $this->queue)->delete();
    }

    /**
     * A payer with a saved method at the test's plugin, whose membership's term ended yesterday, and today.
     *
     * @return array{0: Person, 1: string}
     */
    private function due(): array
    {
        $payer = $this->payer();
        $today = now()->format('Y-m-d');
        $this->paidMembership($payer, $this->planOf(), MembershipTermDays::after($today, -30), MembershipTermDays::after($today, -1));

        return [$payer, $today];
    }
}
