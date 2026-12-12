<?php

declare(strict_types=1);

namespace Plugins\AffiniPay\Tests;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Support\Integrations\MemoryPluginCache;
use App\Support\Integrations\PluginManifest;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Plugins\AffiniPay\AffiniPayPlugin;
use Plugins\AffiniPay\GatewayApi;
use Plugins\AffiniPay\KeptEvent;
use Plugins\AffiniPay\SavedCards;
use Tests\Support\Integrations\Conformance\PaymentInterfaceConformance;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\Integrations\MovingClock;
use Tests\Support\MemoryLogger;

/**
 * The AffiniPay plugin as a test drives it: made as the registry makes it, with complete settings
 * unless a test changes them, the gateway recorded, one memory for every plugin made from it, and a
 * clock the test moves; checkouts begun and completed as the core does; and events posted as the gateway
 * posts them.
 */
final class AffiniPayHarness
{
    /** The clock, which the test moves. */
    public readonly MovingClock $clock;

    /** The gateway, recorded. */
    public readonly RecordedGateway $gateway;

    /** The plugin's short-lived memory, the same for each plugin made here until it is flushed. */
    public private(set) MemoryPluginCache $cache;

    /** The log. */
    public readonly MemoryLogger $log;

    /** The plugin's own store, the same for each plugin made here, which a flush of its memory leaves. */
    public readonly MemoryPluginStore $store;

    /**
     * Everything the plugin is given, fresh.
     */
    public function __construct()
    {
        $this->clock = new MovingClock(new \DateTimeImmutable('@1800000000'));
        $this->gateway = new RecordedGateway($this->clock);
        $this->cache = new MemoryPluginCache($this->clock);
        $this->log = new MemoryLogger;
        $this->store = new MemoryPluginStore;
    }

    /**
     * The random part of an id of a test's own, in letters alone, so no run of it, however the bytes
     * fall, reads as a card's number and has the id refused.
     */
    public static function randomPart(): string
    {
        return PaymentInterfaceConformance::randomPart(random_bytes(8));
    }

    /**
     * Forget all the plugin's short-lived memory holds, as a flush of the cache does.
     */
    public function flushCache(): void
    {
        $this->cache = new MemoryPluginCache($this->clock);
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
     * The plugin, with the settings changed as given: a null value is a setting left unset.
     *
     * @param  array<string, ?string>  $changes  The settings to change.
     */
    public function plugin(array $changes = []): AffiniPayPlugin
    {
        return new AffiniPayPlugin($this->context($changes), new GatewayApi($this->gateway->http, $this->log), $this->clock, $this->log);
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
        $plugin = $this->plugin();
        $request = new PaymentCheckoutRequest($reference, 'key-'.PaymentInterfaceConformance::randomPart(substr(hash('sha256', $reference, true), 0, 16)), new Money($amount, $currency), $saveMethod, 'Dues');
        $start = $plugin->beginCheckout($request);
        if (! $start instanceof PaymentCheckoutStart) {
            return $start;
        }

        return $plugin->completeCheckout(new PaymentCheckoutCompletion($reference, $request->idempotencyKey, $request->amount, $saveMethod, 'Dues', ['token' => $token, 'checkout' => $start->companyReference], $start->companyReference));
    }

    /**
     * The listing of the cards saved in the account.
     */
    public function savedCards(): SavedCards
    {
        return new SavedCards($this->context(), new GatewayApi($this->gateway->http, $this->log));
    }

    /**
     * The plugin's manifest.
     */
    public static function manifest(): PluginManifest
    {
        return PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'AffiniPay');
    }

    /**
     * An event as the gateway posts it to the events address.
     *
     * @param  array<string, mixed>  $event  The event.
     */
    public function call(array $event): IncomingWebhook
    {
        return new IncomingWebhook((string) json_encode($event, JSON_UNESCAPED_SLASHES), 'application/json', ['user-agent' => 'Gateway-Events/1.0'], $this->clock->now());
    }

    /**
     * A transaction as the gateway's event carries it, with the method it was taken with as its reference
     * shows it: the masked number, its expiry, the cardholder's name, address and postal code, a
     * fingerprint and a masked security code.
     *
     * @param  array<string, mixed>  $transaction  The transaction.
     * @return array<string, mixed>
     */
    public static function withMethodAsSent(array $transaction): array
    {
        $method = is_array($transaction['method'] ?? null) ? $transaction['method'] : [];

        return [...$transaction, 'method' => [
            ...$method,
            'type' => 'card',
            'number' => '************4242',
            'card_type' => 'VISA',
            'name' => 'Sample Cardholder',
            'address1' => '1 Sample Street',
            'postal_code' => '00000',
            'fingerprint' => 'fp_never_kept_of_the_card',
            'cvv' => '***',
        ]];
    }

    /**
     * The details of the method {@see withMethodAsSent()} adds, as the call writes them, which what is
     * kept of it never holds.
     *
     * @return list<string>
     */
    public static function neverKept(): array
    {
        return ['"************4242"', 'Sample Cardholder', '1 Sample Street', 'fp_never_kept_of_the_card', '"cvv"'];
    }

    /**
     * A call as it is stored: what is kept of its body, its type, and no headers.
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     */
    public static function stored(IncomingWebhook $call): IncomingWebhook
    {
        return new IncomingWebhook(KeptEvent::of($call), $call->contentType, [], $call->receivedAt);
    }

    /**
     * The plugin's context, with the settings changed as given.
     *
     * @param  array<string, ?string>  $changes  The settings to change.
     */
    private function context(array $changes = []): PluginContext
    {
        $settings = array_filter([...self::settings(), ...$changes], static fn (?string $value): bool => $value !== null);

        return new PluginContext('AffiniPay', new PluginSettings($settings), $this->store, $this->cache);
    }
}
