<?php

declare(strict_types=1);

namespace Providers\AffiniPay\Tests;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\ProviderContext;
use App\Contracts\Capabilities\ProviderSettings;
use App\Enums\Integrations\PaymentOutcome;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Contracts\Config\Repository;
use PHPUnit\Framework\Attributes\Group;
use Providers\AffiniPay\AffiniPayProvider;
use Providers\AffiniPay\GatewayApi;
use Providers\AffiniPay\SavedCards;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\MemoryProviderStore;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * The AffiniPay provider against a test account of the gateway, in the sandbox group, which the default
 * run leaves out: run on purpose with `mh test sandbox`, with `MH_SANDBOX_AFFINI_PAY` set to a JSON object
 * of the provider's settings (`settings`) for a test account and its test-mode keys, the only keys the
 * gateway's test mode takes, and the id of a card saved there (`savedCardId`), which a test saves from
 * the reference's succeeding test card in the gateway's dashboard, since no card number is ever typed
 * here. It charges that card a dollar, charges it again under the same id, refunds the charge and lists
 * the cards. Skipped when it is not set.
 */
#[Group('sandbox')]
final class AffiniPaySandboxTest extends TestCase
{
    /**
     * Its own test passes with the sandbox's settings, in test mode.
     */
    public function test_its_own_test_passes_with_the_sandbox_s_settings(): void
    {
        $outcome = $this->provider()->selfTest();

        $this->assertTrue($outcome->passed, $outcome->detail);
        $this->assertStringContainsString('test mode', $outcome->detail);
    }

    /**
     * The saved card is charged once under one id, read back by it, and refunded.
     */
    public function test_the_saved_card_is_charged_once_under_one_id_read_back_and_refunded(): void
    {
        $provider = $this->provider();
        $reference = 'sandbox-'.bin2hex(random_bytes(8));
        $request = new PaymentChargeRequest($reference, 'key-'.$reference, $this->sandbox()['savedCardId'], new Money(100, 'USD'), 'A sandbox charge');

        $charge = $provider->chargeSavedMethod($request);
        $again = $provider->chargeSavedMethod($request);
        $read = $provider->readCharge($reference);

        $this->assertInstanceOf(PaymentCharge::class, $charge);
        $this->assertSame(PaymentOutcome::Succeeded, $charge->outcome);
        $this->assertInstanceOf(PaymentCharge::class, $again);
        $this->assertSame($charge->providerReference, $again->providerReference);
        $this->assertInstanceOf(PaymentCharge::class, $read);
        $this->assertSame($charge->providerReference, $read->providerReference);
        $this->assertNotNull($charge->providerReference);
        $refund = $provider->refund(new PaymentRefundRequest('refund-'.$reference, 'key-refund-'.$reference, $reference, $charge->providerReference, $charge->amount, $charge->amount));
        $this->assertInstanceOf(PaymentRefund::class, $refund);
        $this->assertNotSame(PaymentOutcome::Failed, $refund->outcome);
    }

    /**
     * The cards saved in the account are listed.
     */
    public function test_the_cards_saved_in_the_account_are_listed(): void
    {
        $page = (new SavedCards($this->context(), $this->app->make(GatewayApi::class)))->page(new PaymentPageRequest);

        $this->assertNotInstanceOf(Refusal::class, $page);
    }

    /**
     * The provider with the sandbox's settings, made as the registry makes it.
     */
    private function provider(): AffiniPayProvider
    {
        return new AffiniPayProvider($this->context(), $this->app->make(GatewayApi::class), $this->app->make(ClockInterface::class), new MemoryLogger);
    }

    /**
     * Its context, with the sandbox's settings.
     */
    private function context(): ProviderContext
    {
        return new ProviderContext('AffiniPay', new ProviderSettings($this->sandbox()['settings']), new MemoryProviderStore);
    }

    /**
     * The sandbox's settings and a saved card; the test is skipped when none is given.
     *
     * @return array{settings: array<string, string>, savedCardId: string}
     */
    private function sandbox(): array
    {
        $given = $this->app->make(Repository::class)->get('sandbox.AffiniPay');
        $sandbox = is_string($given) ? json_decode($given, true) : null;
        if (! is_array($sandbox) || ! is_array($sandbox['settings'] ?? null) || ! is_string($sandbox['savedCardId'] ?? null)) {
            $this->markTestSkipped('MH_SANDBOX_AFFINI_PAY is not set to a test account\'s settings and a card saved there.');
        }
        $settings = [];
        foreach ($sandbox['settings'] as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $settings[$key] = $value;
            }
        }

        return ['settings' => $settings, 'savedCardId' => $sandbox['savedCardId']];
    }
}
