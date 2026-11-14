<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Integrations\PaymentPresentationKind;
use App\Support\Integrations\MemoryPluginCache;
use App\Support\Memberships\Money;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\Factory;
use PHPUnit\Framework\Attributes\Group;
use Plugins\PayPal\LegacyConfirmation;
use Plugins\PayPal\PayPalApi;
use Plugins\PayPal\PayPalPayments;
use Plugins\PayPal\SignedNoticeProof;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * The PayPal plugin against PayPal's own sandbox, in the sandbox group, which the default run leaves
 * out: run on purpose with `mh test sandbox`, with `MH_SANDBOX_PAY_PAL` set to a JSON object of the
 * plugin's settings (`settings`) for a sandbox REST app, its environment `sandbox`. It proves the
 * credentials and begins a checkout, which nobody approves, so it runs out at PayPal and takes nothing.
 * Skipped when it is not set.
 */
#[Group('sandbox')]
final class PayPalSandboxTest extends TestCase
{
    /**
     * Its own test passes with the sandbox's settings.
     */
    public function test_its_own_test_passes_with_the_sandbox_s_settings(): void
    {
        $outcome = $this->plugin()->selfTest();

        $this->assertTrue($outcome->passed, $outcome->detail);
    }

    /**
     * A checkout begins on PayPal's pages and takes nothing.
     */
    public function test_a_checkout_begins_on_paypal_s_pages(): void
    {
        $reference = 'sandbox-'.bin2hex(random_bytes(8));

        $start = $this->plugin()->beginCheckout(new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money(100, 'USD'), false, 'A sandbox checkout', 'https://frontend.example.org/checkout/return', 'https://frontend.example.org/checkout/cancel', 'state-'.bin2hex(random_bytes(12))));

        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $this->assertSame(PaymentPresentationKind::Redirect, $start->presentation->kind);
        $this->assertStringStartsWith('https://www.sandbox.paypal.com/', (string) $start->presentation->address);
    }

    /**
     * The plugin with the sandbox's settings, made as the registry makes it.
     */
    private function plugin(): PayPalPayments
    {
        $clock = $this->app->make(ClockInterface::class);
        $log = new MemoryLogger;
        $api = new PayPalApi(new Factory, $clock);

        return new PayPalPayments(
            new PluginContext('PayPal', new PluginSettings($this->sandbox()), new MemoryPluginStore, new MemoryPluginCache($clock)),
            $api,
            new SignedNoticeProof($api, $log),
            new LegacyConfirmation($api),
            $clock,
        );
    }

    /**
     * The sandbox's settings; the test is skipped when none is given.
     *
     * @return array<string, string>
     */
    private function sandbox(): array
    {
        $given = $this->app->make(Repository::class)->get('sandbox.PayPal');
        $sandbox = is_string($given) ? json_decode($given, true) : null;
        if (! is_array($sandbox) || ! is_array($sandbox['settings'] ?? null) || ($sandbox['settings']['environment'] ?? null) !== 'sandbox') {
            $this->markTestSkipped('MH_SANDBOX_PAY_PAL is not set to the settings of a sandbox REST app.');
        }
        $settings = [];
        foreach ($sandbox['settings'] as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $settings[$key] = $value;
            }
        }

        return $settings;
    }
}
