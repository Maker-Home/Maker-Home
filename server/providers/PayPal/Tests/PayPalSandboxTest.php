<?php

declare(strict_types=1);

namespace Providers\PayPal\Tests;

use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\ProviderContext;
use App\Contracts\Capabilities\ProviderSettings;
use App\Enums\Integrations\PaymentPresentationKind;
use App\Support\Integrations\MemoryProviderCache;
use App\Support\Memberships\Money;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\Factory;
use PHPUnit\Framework\Attributes\Group;
use Providers\PayPal\LegacyConfirmation;
use Providers\PayPal\PayPalApi;
use Providers\PayPal\PayPalPayments;
use Providers\PayPal\SignedNoticeProof;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\MemoryProviderStore;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * The PayPal provider against PayPal's own sandbox, in the sandbox group, which the default run leaves
 * out: run on purpose with `mh test sandbox`, with `MH_SANDBOX_PAY_PAL` set to a JSON object of the
 * provider's settings (`settings`) for a sandbox REST app, its environment `sandbox`. It proves the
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
        $outcome = $this->provider()->selfTest();

        $this->assertTrue($outcome->passed, $outcome->detail);
    }

    /**
     * A checkout begins on PayPal's pages and takes nothing.
     */
    public function test_a_checkout_begins_on_paypal_s_pages(): void
    {
        $reference = 'sandbox-'.bin2hex(random_bytes(8));

        $start = $this->provider()->beginCheckout(new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money(100, 'USD'), false, 'A sandbox checkout', 'https://frontend.example.org/checkout/return', 'https://frontend.example.org/checkout/cancel', 'state-'.bin2hex(random_bytes(12))));

        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $this->assertSame(PaymentPresentationKind::Redirect, $start->presentation->kind);
        $this->assertStringStartsWith('https://www.sandbox.paypal.com/', (string) $start->presentation->address);
    }

    /**
     * The provider with the sandbox's settings, made as the registry makes it.
     */
    private function provider(): PayPalPayments
    {
        $clock = $this->app->make(ClockInterface::class);
        $log = new MemoryLogger;
        $api = new PayPalApi(new Factory, $clock);

        return new PayPalPayments(
            new ProviderContext('PayPal', new ProviderSettings($this->sandbox()), new MemoryProviderStore, new MemoryProviderCache($clock)),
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
