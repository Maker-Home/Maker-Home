<?php

declare(strict_types=1);

namespace Tests\Feature\Checkouts;

use App\Models\Checkouts\Checkout;
use App\Services\Checkouts\Checkouts;
use App\Support\Checkouts\CheckoutView;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Integrations\ConcurrentPluginHold;
use Tests\Support\Integrations\FakePaymentPlugin;
use Tests\Support\Payments\GivenPaymentPluginUses;

/**
 * The completion of a checkout that saves a method and Disable of its plugin, sent at one moment
 * (docs/design.md INT-15, PAY-9): the completion reads the plugin's row under a shared lock first, and
 * Disable locks it for update before its checks. A Disable that comes first holds the completion until it
 * commits, and the completion is then refused; a completion that comes first holds Disable, which then
 * counts the saving not yet settled and is refused. Two writes that hold the plugin at once do not wait on
 * each other. The Disable runs in a process of its own. Each plugin is the test's own, taken out of the
 * payment settings, so the checkout alone depends on it.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class MethodCheckoutPluginRacesTest extends CheckoutsTestCase
{
    public function test_a_completion_sent_while_the_plugin_is_disabled_waits_and_is_refused(): void
    {
        [$plugin, $checkout, $entry] = $this->savingAtItsOwnPlugin();
        $disable = new ConcurrentPluginHold(['work' => 'disableHeld', 'folders' => [$this->folders->root], 'pluginId' => $plugin->id->value, 'watch' => (int) DB::scalar('SELECT pg_backend_pid()')]);
        $disable->ready();
        $this->assertSame("held\n", $disable->line(), 'Disable was refused.');

        $result = $this->app->make(Checkouts::class)->complete($checkout, $entry);

        [$said, $errors, $exit] = $disable->finish();
        $this->assertSame([0, '', 'waited'], [$exit, $errors, $said], 'The completion waited for Disable.');
        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame('pluginNotOffered', $result->code->value);
        $this->assertNull($this->checkoutOf($checkout->public_id)->completed_at);
    }

    public function test_a_disable_sent_while_a_completion_holds_the_plugin_waits_and_is_refused(): void
    {
        [$plugin, $checkout, $entry] = $this->savingAtItsOwnPlugin();
        DB::beginTransaction();
        try {
            $this->assertInstanceOf(CheckoutView::class, $this->app->make(Checkouts::class)->complete($checkout, $entry));
            $disable = new ConcurrentPluginHold(['work' => 'disable', 'folders' => [$this->folders->root], 'pluginId' => $plugin->id->value]);
            $waited = ConcurrentPluginHold::waitsOnALock(DB::connection(), $disable->ready());
            DB::commit();
            [$said, $errors, $exit] = $disable->finish();
        } finally {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }

        $this->assertTrue($waited, 'Disable waited for the completion.');
        $this->assertSame([0, ''], [$exit, $errors]);
        $this->assertSame("stillDependedOn\nThe {$plugin->name()} plugin cannot be disabled yet: It has 1 checkouts that save a payment method not yet settled; disable it once they are settled.", $said);
        $this->assertNotNull($this->checkoutOf($checkout->public_id)->completed_at);
        DB::table('jobs')->where('queue', $this->queue)->delete();
    }

    public function test_two_holds_of_the_plugin_at_once_do_not_wait_on_each_other(): void
    {
        [$plugin, $checkout, $entry] = $this->savingAtItsOwnPlugin();
        $hold = new ConcurrentPluginHold(['work' => 'hold', 'folders' => [$this->folders->root], 'pluginId' => $plugin->id->value]);
        $hold->ready();
        $this->assertSame("on\n", $hold->line());

        $result = $this->app->make(Checkouts::class)->complete($checkout, $entry);

        $hold->release();
        [$said, $errors, $exit] = $hold->finish();
        $this->assertSame([0, '', 'released'], [$exit, $errors, $said], 'The completion did not wait for the other hold.');
        $this->assertInstanceOf(CheckoutView::class, $result);
        $this->assertNotNull($this->checkoutOf($checkout->public_id)->completed_at);
        DB::table('jobs')->where('queue', $this->queue)->delete();
    }

    /**
     * A checkout begun to save a method for a person with none, at a plugin of the test's own that nothing
     * else depends on, out of the payment settings once it is begun; and the entry that completes it.
     *
     * @return array{0: InstalledPlugin, 1: Checkout, 2: array<string, mixed>}
     */
    private function savingAtItsOwnPlugin(): array
    {
        $plugin = $this->fakePlugin();
        $checkout = $this->checkouts->methodCheckout($this->people->person(), $plugin)->view->checkout;
        GivenPaymentPluginUses::remove($this->settings, $plugin);

        return [$plugin, $checkout, ['checkout' => FakePaymentPlugin::checkoutId($checkout->charge_reference), 'testOutcome' => 'succeeded']];
    }
}
