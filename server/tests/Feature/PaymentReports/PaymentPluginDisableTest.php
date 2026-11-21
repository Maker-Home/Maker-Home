<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Enums\Integrations\PluginState;
use App\Enums\Payments\PaymentsMethodEnd;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\PaymentMethod;
use App\Services\Integrations\PluginAdministration;
use App\Services\PaymentReports\RefundWorker;
use App\Services\Payments\PaymentMethods;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Payments\HandOverOrdered;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\Payments\GivenPaymentPluginUses;

/**
 * What a payment plugin's records ask of Disable (docs/design.md INT-15, PAY-49): it is refused, in the
 * design's words, while the plugin keeps a saved method, or has a charge, a removal of a saved method, a
 * hand-over or a refund not yet settled, each counted above nothing, and allowed once they are settled.
 * Each plugin is taken out of the payment settings first, as an admin would, so its records alone are
 * asked. Money moves, so each rule has its test.
 */
final class PaymentPluginDisableTest extends PaymentReportsTestCase
{
    public function test_a_kept_method_and_a_charge_not_settled_refuse_disable_then_a_removal_and_once_settled_it_is_allowed(): void
    {
        $plugin = $this->fakePlugin();
        GivenPaymentPluginUses::remove($this->settings, $plugin);
        $person = $this->people->person();
        $method = $this->savedFake($person, $plugin);
        $this->payments->charge($this->ledgerRows->invoice($person, [1000]));

        $this->assertSame("The {$plugin->name()} plugin cannot be disabled yet: It keeps 1 saved payment methods; those members save one at another company first. It has 1 charges not yet settled; disable it once they are settled.", $this->refusalOf($plugin));

        $this->work();
        $this->assertSame("The {$plugin->name()} plugin cannot be disabled yet: It keeps 1 saved payment methods; those members save one at another company first.", $this->refusalOf($plugin), 'A charge settled no longer counts.');

        $this->app->make(PaymentMethods::class)->remove($method);
        $this->assertSame("The {$plugin->name()} plugin cannot be disabled yet: It has 1 removals of a saved method not yet settled; disable it once they are settled.", $this->refusalOf($plugin));

        $this->work();
        $this->assertInstanceOf(InstalledPlugin::class, $this->disable($plugin));
    }

    public function test_a_hand_over_waiting_at_the_plugin_refuses_disable_until_it_is_settled(): void
    {
        $old = $this->fakePlugin();
        $receiving = $this->fakePlugin();
        GivenPaymentPluginUses::remove($this->settings, $receiving);
        $method = $this->savedFake($this->people->person(), $old);
        $ordered = $this->app->make(PaymentMethods::class)->orderHandOver($receiving, [['oldToken' => $this->app->make(PaymentMethods::class)->tokenOf($method), 'newToken' => 'fake-pm-succeeded-waits'.bin2hex(random_bytes(3))]]);
        $this->assertInstanceOf(HandOverOrdered::class, $ordered);
        $this->work();

        $this->assertSame("The {$receiving->name()} plugin cannot be disabled yet: It has 1 hand-overs not yet settled; disable it once they are settled.", $this->refusalOf($receiving), 'The company does not hold it yet, so it waits.');

        $this->travel(PaymentsSettings::DEFAULT_HAND_OVER_GIVE_UP_AFTER_SECONDS + 60)->seconds();
        $this->settle();
        $this->work();
        $this->assertSame(PaymentsMethodEnd::NotHeld, $this->stored(PaymentMethod::class)->where('handed_over_from_id', $method->id)->sole()->end_reason);
        $this->assertInstanceOf(InstalledPlugin::class, $this->disable($receiving), 'A hand-over given up is settled.');
    }

    public function test_a_refund_not_yet_settled_refuses_disable_until_it_is_settled(): void
    {
        $paid = $this->paid([1800], refunds: 'pending');
        GivenPaymentPluginUses::remove($this->settings, $paid['plugin']);
        $order = $this->confirmed($paid['payment'], 500);
        $this->work();
        DB::transaction(function () use ($paid): void {
            foreach ($this->stored(PaymentMethod::class)->where('plugin_id', $paid['plugin']->recordId)->whereNull('ended_at')->get() as $method) {
                $this->app->make(PaymentMethods::class)->end($method, PaymentsMethodEnd::Removed);
            }
        });

        $this->assertSame("The {$paid['plugin']->name()} plugin cannot be disabled yet: It has 1 refunds not yet settled; disable it once they are settled.", $this->refusalOf($paid['plugin']));

        $this->travel(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();
        $settled = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): RefundOrder|Refusal => $this->app->make(RefundWorker::class)->settleByHand($this->fresh($order), null, null)));
        $this->assertInstanceOf(RefundOrder::class, $settled);
        $this->assertInstanceOf(InstalledPlugin::class, $this->disable($paid['plugin']));
    }

    /**
     * Ask to switch a plugin off, as an admin does.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function disable(InstalledPlugin $plugin): InstalledPlugin|Refusal
    {
        return $this->actors->actingAs(FakeActorContext::person(), fn (): InstalledPlugin|Refusal => DB::transaction(fn (): InstalledPlugin|Refusal => $this->app->make(PluginAdministration::class)->changeState($this->installed($plugin->name()), PluginState::Off)));
    }

    /**
     * The words a person reads where switching a plugin off is refused.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function refusalOf(InstalledPlugin $plugin): string
    {
        $refused = $this->disable($plugin);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('stillDependedOn', $refused->code->value);

        return $refused->message;
    }
}
