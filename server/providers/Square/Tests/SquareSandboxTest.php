<?php

declare(strict_types=1);

namespace Providers\Square\Tests;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentOutsidePage;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\ProviderContext;
use App\Contracts\Capabilities\ProviderSettings;
use App\Enums\Integrations\PaymentOutcome;
use App\Support\Integrations\MemoryProviderCache;
use App\Support\Memberships\Money;
use Illuminate\Contracts\Config\Repository;
use PHPUnit\Framework\Attributes\Group;
use Providers\Square\NotificationProof;
use Providers\Square\NotificationReport;
use Providers\Square\SquareApi;
use Providers\Square\SquareProvider;
use Providers\Square\SquareReading;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\MemoryProviderStore;
use Tests\TestCase;

/**
 * The Square provider against Square's sandbox, in the sandbox group, which the default run leaves out:
 * run on purpose with `mh test sandbox`, with `MH_SANDBOX_SQUARE` set to a JSON object holding the
 * provider's settings (`settings`) for a sandbox application and its sandbox seller, the sandbox setting
 * on. It saves a card from the sandbox's test token `cnon:card-nonce-ok`, charges it, reads the charge by
 * the system's reference, gives part of it back and reads the location's payments of the last hour.
 * Skipped when it is not set.
 */
#[Group('sandbox')]
final class SquareSandboxTest extends TestCase
{
    /** The sandbox's single-use token of a card that is taken. */
    private const string GOOD_TOKEN = 'cnon:card-nonce-ok';

    /**
     * Its own test passes with the sandbox's settings.
     */
    public function test_its_own_test_passes_with_the_sandbox_s_settings(): void
    {
        $outcome = $this->provider()->selfTest();

        $this->assertTrue($outcome->passed, $outcome->detail);
    }

    /**
     * A card saved from a token is charged read back and refunded in part.
     */
    public function test_a_card_saved_from_a_token_is_charged_read_back_and_refunded_in_part(): void
    {
        $provider = $this->provider();
        $run = bin2hex(random_bytes(6));

        $begun = $provider->beginCheckout(new PaymentCheckoutRequest('sbx-save-'.$run, 'sbx-save-'.$run, new Money(0, 'USD'), true, 'Sandbox card'));
        $this->assertInstanceOf(PaymentCheckoutStart::class, $begun);
        $saved = $provider->completeCheckout(new PaymentCheckoutCompletion('sbx-save-'.$run, 'sbx-save-'.$run, new Money(0, 'USD'), true, 'Sandbox card', ['sourceId' => self::GOOD_TOKEN, 'checkout' => $begun->providerReference], $begun->providerReference));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $saved);
        $this->assertNotNull($saved->savedMethod);
        $charge = $provider->chargeSavedMethod(new PaymentChargeRequest('sbx-charge-'.$run, 'sbx-charge-'.$run, $saved->savedMethod->token, new Money(100, 'USD'), 'Sandbox charge'));
        $this->assertInstanceOf(PaymentCharge::class, $charge);
        $read = $provider->readCharge('sbx-charge-'.$run);
        $refund = $provider->refund(new PaymentRefundRequest('sbx-refund-'.$run, 'sbx-refund-'.$run, 'sbx-charge-'.$run, (string) $charge->providerReference, new Money(50, 'USD'), new Money(100, 'USD')));
        $now = $this->app->make(ClockInterface::class)->now();
        $outside = $provider->readOutsidePayments(new PaymentPeriodRequest($now->modify('-1 hour'), $now->modify('+1 minute')));

        $this->assertSame(PaymentOutcome::Succeeded, $charge->outcome);
        $this->assertInstanceOf(PaymentCharge::class, $read);
        $this->assertSame($charge->providerReference, $read->providerReference);
        $this->assertInstanceOf(PaymentRefund::class, $refund);
        $this->assertInstanceOf(PaymentOutsidePage::class, $outside);
        $this->assertTrue($provider->removeMethod($saved->savedMethod->token));
    }

    /**
     * The provider with the sandbox's settings, made as the registry makes it.
     */
    private function provider(): SquareProvider
    {
        $api = $this->app->make(SquareApi::class);
        $clock = $this->app->make(ClockInterface::class);

        return new SquareProvider(
            new ProviderContext('Square', new ProviderSettings($this->settings()), new MemoryProviderStore, new MemoryProviderCache($clock)),
            $api,
            new NotificationProof,
            new SquareReading($api),
            new NotificationReport,
            $clock,
        );
    }

    /**
     * The sandbox's settings; the test is skipped when none are given.
     *
     * @return array<string, string|bool>
     */
    private function settings(): array
    {
        $given = $this->app->make(Repository::class)->get('sandbox.Square');
        $sandbox = is_string($given) ? json_decode($given, true) : null;
        if (! is_array($sandbox) || ! is_array($sandbox['settings'] ?? null)) {
            $this->markTestSkipped('MH_SANDBOX_SQUARE is not set to the sandbox\'s settings.');
        }
        $settings = [];
        foreach ($sandbox['settings'] as $key => $value) {
            if (is_string($key) && (is_string($value) || is_bool($value))) {
                $settings[$key] = $value;
            }
        }

        return $settings;
    }
}
