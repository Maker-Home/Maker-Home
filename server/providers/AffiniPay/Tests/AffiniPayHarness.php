<?php

declare(strict_types=1);

namespace Providers\AffiniPay\Tests;

use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\ProviderContext;
use App\Contracts\Capabilities\ProviderSettings;
use App\Support\Integrations\MemoryProviderCache;
use App\Support\Integrations\ProviderManifest;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Providers\AffiniPay\AffiniPayProvider;
use Providers\AffiniPay\GatewayApi;
use Providers\AffiniPay\SavedCards;
use Tests\Support\Integrations\MemoryProviderStore;
use Tests\Support\Integrations\MovingClock;
use Tests\Support\MemoryLogger;

/**
 * The AffiniPay provider as a test drives it: made as the registry makes it, with complete settings
 * unless a test changes them, the gateway recorded, one memory for every provider made from it, and a
 * clock the test moves; checkouts begun and completed as the core does; and events posted as the gateway
 * posts them.
 */
final class AffiniPayHarness
{
    /** The clock, which the test moves. */
    public readonly MovingClock $clock;

    /** The gateway, recorded. */
    public readonly RecordedGateway $gateway;

    /** The provider's short-lived memory, the same for each provider made here. */
    public readonly MemoryProviderCache $cache;

    /** The log. */
    public readonly MemoryLogger $log;

    /**
     * Everything the provider is given, fresh.
     */
    public function __construct()
    {
        $this->clock = new MovingClock(new \DateTimeImmutable('@1800000000'));
        $this->gateway = new RecordedGateway($this->clock);
        $this->cache = new MemoryProviderCache($this->clock);
        $this->log = new MemoryLogger;
    }

    /**
     * Complete settings, as an admin saves them.
     *
     * @return array<string, string>
     */
    public static function settings(): array
    {
        return ['secretKey' => RecordedGateway::SECRET_KEY, 'publicKey' => RecordedGateway::PUBLIC_KEY];
    }

    /**
     * The provider, with the settings changed as given: a null value is a setting left unset.
     *
     * @param  array<string, ?string>  $changes  The settings to change.
     */
    public function provider(array $changes = []): AffiniPayProvider
    {
        return new AffiniPayProvider($this->context($changes), new GatewayApi($this->gateway->http), $this->clock, $this->log);
    }

    /**
     * Begin a checkout and complete it with a one-time token, as the core does: the entry names the
     * checkout it was begun for.
     *
     * @param  string  $reference  The system's own id for its charge.
     * @param  int  $amount  What it charges, in cents.
     * @param  bool  $saveMethod  Whether it saves the card.
     * @param  string  $token  The one-time token.
     * @param  string  $currency  The currency it charges in.
     */
    public function complete(string $reference, int $amount, bool $saveMethod, string $token, string $currency = 'USD'): PaymentCheckoutOutcome|Refusal
    {
        $provider = $this->provider();
        $request = new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money($amount, $currency), $saveMethod, 'Dues');
        $start = $provider->beginCheckout($request);
        if (! $start instanceof PaymentCheckoutStart) {
            return $start;
        }

        return $provider->completeCheckout(new PaymentCheckoutCompletion($reference, $request->idempotencyKey, $request->amount, $saveMethod, 'Dues', ['token' => $token, 'checkout' => $start->providerReference], $start->providerReference));
    }

    /**
     * The listing of the cards saved in the account.
     */
    public function savedCards(): SavedCards
    {
        return new SavedCards($this->context(), new GatewayApi($this->gateway->http));
    }

    /**
     * The provider's manifest.
     */
    public static function manifest(): ProviderManifest
    {
        return ProviderManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'AffiniPay');
    }

    /**
     * An event as the gateway posts it to the events address.
     *
     * @param  array<string, mixed>  $event  The event.
     */
    public function call(array $event): IncomingCall
    {
        return new IncomingCall((string) json_encode($event, JSON_UNESCAPED_SLASHES), 'application/json', ['user-agent' => 'Gateway-Events/1.0'], $this->clock->now());
    }

    /**
     * A call as it is stored: its body and its type, and no headers.
     *
     * @param  IncomingCall  $call  The call as it arrived.
     */
    public static function stored(IncomingCall $call): IncomingCall
    {
        return new IncomingCall($call->body, $call->contentType, [], $call->receivedAt);
    }

    /**
     * The provider's context, with the settings changed as given.
     *
     * @param  array<string, ?string>  $changes  The settings to change.
     */
    private function context(array $changes = []): ProviderContext
    {
        $settings = array_filter([...self::settings(), ...$changes], static fn (?string $value): bool => $value !== null);

        return new ProviderContext('AffiniPay', new ProviderSettings($settings), new MemoryProviderStore, $this->cache);
    }
}
