<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsMethodEnd;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\PaymentMethod;
use App\Services\Payments\PaymentMethods;
use App\Support\ActedBy;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Integrations\ConcurrentPluginHold;
use Tests\Support\Payments\GivenPaymentPluginUses;

/**
 * A refund's confirmation and Disable of the plugin that took the payment, sent at one moment
 * (docs/design.md INT-15, PAY-50): the confirmation reads the plugin's row under a shared lock first, and
 * Disable locks it for update before its checks. A Disable that comes first holds the confirmation until it
 * commits, and the confirmation is then refused; a confirmation that comes first holds Disable, which then
 * counts the refund and is refused. Two writes that hold the plugin at once do not wait on each other. The
 * Disable runs in a process of its own. Each plugin is the test's own, taken out of the payment settings
 * and with its saved methods ended, so the refund alone depends on it.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class RefundConfirmPluginRacesTest extends PaymentReportsTestCase
{
    public function test_a_confirmation_sent_while_the_plugin_is_disabled_waits_and_is_refused(): void
    {
        [$plugin, $order] = $this->orderAtItsOwnPlugin();
        [$admin] = $this->admin();
        $disable = new ConcurrentPluginHold(['work' => 'disableHeld', 'folders' => [$this->folders->root], 'pluginId' => $plugin->id->value, 'watch' => (int) DB::scalar('SELECT pg_backend_pid()')]);
        $disable->ready();
        $this->assertSame("held\n", $disable->line(), 'Disable was refused.');

        $result = $this->orders()->confirm($order, ActedBy::person($admin));

        [$said, $errors, $exit] = $disable->finish();
        $this->assertSame([0, '', 'waited'], [$exit, $errors, $said], 'The confirmation waited for Disable.');
        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame('pluginNotOffered', $result->code->value);
        $this->assertSame(PaymentReportsRefundState::AwaitingConfirmation, $this->fresh($order)->state);
    }

    public function test_a_disable_sent_while_a_confirmation_holds_the_plugin_waits_and_is_refused(): void
    {
        [$plugin, $order] = $this->orderAtItsOwnPlugin();
        [$admin] = $this->admin();
        DB::beginTransaction();
        try {
            $this->assertInstanceOf(RefundOrder::class, $this->orders()->confirm($order, ActedBy::person($admin)));
            $disable = new ConcurrentPluginHold(['work' => 'disable', 'folders' => [$this->folders->root], 'pluginId' => $plugin->id->value]);
            $waited = ConcurrentPluginHold::waitsOnALock(DB::connection(), $disable->ready());
            DB::commit();
            [$said, $errors, $exit] = $disable->finish();
        } finally {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }

        $this->assertTrue($waited, 'Disable waited for the confirmation.');
        $this->assertSame([0, ''], [$exit, $errors]);
        $this->assertSame("stillDependedOn\nThe {$plugin->name()} plugin cannot be disabled yet: It has 1 refunds not yet settled; disable it once they are settled.", $said);
        $this->assertSame(PaymentReportsRefundState::Ordered, $this->fresh($order)->state);
        DB::table('jobs')->where('queue', $this->queue)->delete();
    }

    public function test_two_holds_of_the_plugin_at_once_do_not_wait_on_each_other(): void
    {
        [$plugin, $order] = $this->orderAtItsOwnPlugin();
        [$admin] = $this->admin();
        $hold = new ConcurrentPluginHold(['work' => 'hold', 'folders' => [$this->folders->root], 'pluginId' => $plugin->id->value]);
        $hold->ready();
        $this->assertSame("on\n", $hold->line());

        $result = $this->orders()->confirm($order, ActedBy::person($admin));

        $hold->release();
        [$said, $errors, $exit] = $hold->finish();
        $this->assertSame([0, '', 'released'], [$exit, $errors, $said], 'The confirmation did not wait for the other hold.');
        $this->assertInstanceOf(RefundOrder::class, $result);
        $this->assertSame(PaymentReportsRefundState::Ordered, $this->fresh($order)->state);
        DB::table('jobs')->where('queue', $this->queue)->delete();
    }

    /**
     * An order of a refund awaiting confirmation, of a payment taken through a plugin of the test's own that
     * nothing else depends on: out of the payment settings, its saved methods ended.
     *
     * @return array{0: InstalledPlugin, 1: RefundOrder}
     */
    private function orderAtItsOwnPlugin(): array
    {
        $paid = $this->paid([1800]);
        GivenPaymentPluginUses::remove($this->settings, $paid['plugin']);
        DB::transaction(function () use ($paid): void {
            foreach ($this->stored(PaymentMethod::class)->where('plugin_id', $paid['plugin']->recordId)->whereNull('ended_at')->get() as $method) {
                $this->app->make(PaymentMethods::class)->end($method, PaymentsMethodEnd::Removed);
            }
        });

        return [$paid['plugin'], $this->ordered($paid['payment'], 500)];
    }
}
