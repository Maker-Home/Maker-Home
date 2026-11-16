<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Plugins\PayPal\Tests\PayPalHarness;
use Psr\Log\LoggerInterface;

/**
 * What the PayPal plugin keeps of a legacy notification, as the core is handed its receiver: through the
 * real registry and the guard's card check (docs/design.md PAY-1, R317, INT-9, R350). A notice kept whole
 * is read field by field, PayPal's receipt id set apart as PayPal's own id, so a genuine notice of a
 * payment by card is stored; a card's number in any other field is the plugin's nonsense, recorded as a
 * fault, and nothing of the call is kept.
 */
final class PayPalKeptNoticeGuardTest extends IntegrationsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PluginFolders::class, new PluginFolders([base_path('plugins'), base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
    }

    public function test_a_notice_with_paypal_s_receipt_id_is_kept_whole_and_one_with_a_card_s_number_elsewhere_is_not(): void
    {
        $plugin = $this->enable('PayPal', PluginState::InUse, PayPalHarness::settings());
        $receiver = $this->app->make(PluginRegistry::class)->webhookReceiver($plugin);
        $this->assertNotInstanceOf(Refusal::class, $receiver);
        $at = new \DateTimeImmutable('@1800000000');
        $receipt = PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment(['receipt_id' => '3012-5109-3782-6103']));
        $card = PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment(['receipt_id' => '3012-5109-3782-6103', 'invoice' => '4111 1111 1111 1111']));

        $kept = $receiver->keep(PayPalHarness::legacy($receipt, $at));
        $refused = $receiver->keep(PayPalHarness::legacy($card, $at));

        $this->assertSame($receipt, $kept, 'A genuine notice of a payment by card is kept whole, so PayPal can confirm it byte for byte.');
        $this->assertInstanceOf(Refusal::class, $refused, 'A card\'s number in another field is never kept.');
        $this->assertSame(RefusalCode::Unavailable, $refused->code);
        $this->assertSame(['nonsense'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('type')->all());
        $this->assertStringNotContainsString('4111', (string) json_encode(DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('summary')->all()));
    }
}
