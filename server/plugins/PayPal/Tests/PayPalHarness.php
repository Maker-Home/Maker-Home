<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Support\Integrations\MemoryPluginCache;
use Plugins\PayPal\LegacyConfirmation;
use Plugins\PayPal\PayPalApi;
use Plugins\PayPal\PayPalPayments;
use Plugins\PayPal\PayPalReading;
use Plugins\PayPal\PayPalSettings;
use Plugins\PayPal\PayPalSubscriptionPayments;
use Plugins\PayPal\SignedNoticeProof;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\Integrations\MovingClock;
use Tests\Support\MemoryLogger;

/**
 * The PayPal plugin as a test drives it: made as the registry makes it, with complete settings for the
 * sandbox unless a test changes them, its store and its memory in memory, and PayPal recorded; signed
 * notifications signed as PayPal signs them, with a key of the run's own, and legacy notifications as
 * PayPal posts them.
 */
final class PayPalHarness
{
    /** The webhook's id, which signed notifications are signed for. */
    public const string WEBHOOK_ID = '8PT597110X687430LKGECATA';

    /** The account's merchant id. */
    public const string MERCHANT_ID = 'C8XQK2MZ7ABCD';

    /** The account's primary email address. */
    public const string ACCOUNT_EMAIL = 'payments@example.org';

    /** The headers its manifest keeps of a call, as the door stores them. */
    public const array KEPT_HEADERS = ['paypal-transmission-sig'];

    /** The address a signed notification names its certificate at. */
    public const string CERTIFICATE_ADDRESS = 'https://api.sandbox.paypal.com/v1/notifications/certs/'.RecordedPayPal::CERTIFICATE_ID;

    /** @var ?array{key: \OpenSSLAsymmetricKey, certificate: string} The run's signing key and its certificate. */
    private static ?array $signing = null;

    /** PayPal, recorded. */
    public readonly RecordedPayPal $paypal;

    /** The plugin's own store. */
    public readonly MemoryPluginStore $store;

    /** The clock the plugin is given. */
    public readonly MovingClock $clock;

    /** The plugin's own memory. */
    public readonly MemoryPluginCache $cache;

    /** The log. */
    public readonly MemoryLogger $log;

    /**
     * Everything the plugin is given, fresh.
     *
     * @param  \DateTimeImmutable  $now  The time its clock shows first.
     */
    public function __construct(\DateTimeImmutable $now = new \DateTimeImmutable('@1800000000'))
    {
        $this->paypal = new RecordedPayPal;
        $this->paypal->certificate = self::signing()['certificate'];
        $this->store = new MemoryPluginStore;
        $this->clock = new MovingClock($now);
        $this->cache = new MemoryPluginCache($this->clock);
        $this->log = new MemoryLogger;
    }

    /**
     * Complete settings, as an admin saves them.
     *
     * @return array<string, string|bool>
     */
    public static function settings(): array
    {
        return [
            PayPalSettings::SANDBOX_SETTING => true,
            'clientId' => RecordedPayPal::CLIENT_ID,
            'clientSecret' => RecordedPayPal::CLIENT_SECRET,
            'webhookId' => self::WEBHOOK_ID,
            'merchantId' => self::MERCHANT_ID,
            'accountEmail' => self::ACCOUNT_EMAIL,
        ];
    }

    /**
     * The plugin, with the settings changed as given: a null value is a setting left unset.
     *
     * @param  array<string, string|bool|null>  $changes  The settings to change.
     */
    public function plugin(array $changes = []): PayPalPayments
    {
        $settings = array_filter([...self::settings(), ...$changes], static fn (string|bool|null $value): bool => $value !== null);
        $api = new PayPalApi($this->paypal->http, $this->clock, $this->paypal->library());

        return new PayPalPayments(
            new PluginContext('PayPal', new PluginSettings($settings), $this->store, $this->cache),
            $api,
            new SignedNoticeProof($api, $this->log),
            new LegacyConfirmation($api),
            new PayPalReading($api, $this->clock, $this->log),
            new PayPalSubscriptionPayments($api),
            $this->clock,
            $this->log,
        );
    }

    /**
     * A signed notification as it arrives at the door, signed as PayPal signs it.
     *
     * @param  array<string, mixed>  $event  The event, as PayPal writes it.
     * @param  \DateTimeImmutable  $sentAt  When PayPal sent it, which its transmission time says.
     * @param  \DateTimeImmutable  $arrivedAt  When it arrives.
     * @param  array<string, string>  $headers  Headers to change.
     * @param  string  $webhookId  The webhook it is signed for.
     * @param  ?string  $transmission  Its transmission's id, which the signature covers; null for one of its own.
     */
    public static function signed(array $event, \DateTimeImmutable $sentAt, \DateTimeImmutable $arrivedAt, array $headers = [], string $webhookId = self::WEBHOOK_ID, ?string $transmission = null): IncomingWebhook
    {
        $body = (string) json_encode($event, JSON_UNESCAPED_SLASHES);
        $transmission ??= 'b2384410-'.substr(hash('sha256', $body.$sentAt->format('U')), 0, 4).'-11ee-a1b2-'.substr(hash('sha256', $body), 0, 12);
        $time = $sentAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        openssl_sign($transmission.'|'.$time.'|'.$webhookId.'|'.sprintf('%u', crc32($body)), $signature, self::signing()['key'], OPENSSL_ALGO_SHA256);

        return new IncomingWebhook($body, 'application/json', [...[
            'paypal-transmission-id' => $transmission,
            'paypal-transmission-time' => $time,
            'paypal-transmission-sig' => base64_encode((string) $signature),
            'paypal-cert-url' => self::CERTIFICATE_ADDRESS,
            'paypal-auth-algo' => 'SHA256withRSA',
            'user-agent' => 'PayPal/AUHD-214.0-58066385',
        ], ...$headers], $arrivedAt);
    }

    /**
     * An event about a capture, as PayPal's webhooks write it.
     *
     * @param  string  $eventId  The event's id.
     * @param  string  $type  Its type.
     * @param  string  $captureId  The capture.
     * @param  string  $status  The capture's status.
     * @param  ?string  $customId  The reference PayPal kept.
     * @param  string  $value  The amount.
     * @return array<string, mixed>
     */
    public static function captureEvent(string $eventId, string $type, string $captureId, string $status, ?string $customId, string $value = '18.00'): array
    {
        return [
            'id' => $eventId,
            'event_version' => '1.0',
            'create_time' => '2027-01-15T08:00:05.000Z',
            'resource_type' => 'capture',
            'resource_version' => '2.0',
            'event_type' => $type,
            'summary' => 'Payment completed for $ '.$value.' USD',
            'resource' => array_filter([
                'id' => $captureId,
                'amount' => ['currency_code' => 'USD', 'value' => $value],
                'final_capture' => true,
                'seller_protection' => ['status' => 'ELIGIBLE'],
                'status' => $status,
                'custom_id' => $customId,
                'create_time' => '2027-01-15T08:00:00Z',
                'update_time' => '2027-01-15T08:00:01Z',
            ], static fn (mixed $value): bool => $value !== null),
            'links' => [['href' => 'https://api.sandbox.paypal.com/v1/notifications/webhooks-events/'.$eventId, 'rel' => 'self', 'method' => 'GET']],
        ];
    }

    /**
     * An event about a capture taken by card, its resource carrying the card as PayPal's capture can: the
     * cardholder's name, the billing address, the card's first six digits and the code of its security
     * code's check, beside the display hints.
     *
     * @param  array<string, mixed>  $event  The event.
     * @return array<string, mixed>
     */
    public static function withCardAsSent(array $event): array
    {
        $resource = is_array($event['resource'] ?? null) ? $event['resource'] : [];

        return [...$event, 'resource' => [
            ...$resource,
            'payment_source' => ['card' => [
                'name' => 'Sample Cardholder',
                'last_digits' => '4242',
                'brand' => 'VISA',
                'billing_address' => ['address_line_1' => '1 Sample Street', 'admin_area_2' => 'Sampletown', 'postal_code' => '00000', 'country_code' => 'US'],
                'bin_details' => ['bin' => '424242'],
            ]],
            'processor_response' => ['avs_code' => 'Y', 'cvv_code' => 'M', 'response_code' => '0000'],
        ]];
    }

    /**
     * The details of the card {@see withCardAsSent()} adds, as the call writes them, which what is kept of
     * it never holds.
     *
     * @return list<string>
     */
    public static function neverKept(): array
    {
        return ['Sample Cardholder', '1 Sample Street', '"424242"', '"cvv_code"'];
    }

    /**
     * A legacy notification's body, as PayPal posts it, form-encoded, in the order given.
     *
     * @param  array<string, string>  $fields  Its variables.
     */
    public static function legacyBody(array $fields): string
    {
        return http_build_query($fields, '', '&', PHP_QUERY_RFC1738);
    }

    /**
     * A legacy notification as it arrives at the door.
     *
     * @param  string  $body  Its body.
     * @param  \DateTimeImmutable  $arrivedAt  When it arrives.
     */
    public static function legacy(string $body, \DateTimeImmutable $arrivedAt): IncomingWebhook
    {
        return new IncomingWebhook($body, 'application/x-www-form-urlencoded', ['user-agent' => 'PayPal IPN ( https://www.paypal.com/ipn )'], $arrivedAt);
    }

    /**
     * A subscription's payment, as a legacy notification of PayPal's sandbox carries it, with `test_ipn`.
     *
     * @param  array<string, string>  $changes  Variables to change or add.
     * @return array<string, string>
     */
    public static function subscriptionPayment(array $changes = []): array
    {
        return [...[
            'mc_gross' => '45.00',
            'protection_eligibility' => 'Eligible',
            'payer_id' => 'LPLWNMTBWMFAY',
            'payment_date' => '08:30:00 Jan 14, 2027 PST',
            'payment_status' => 'Completed',
            'charset' => 'windows-1252',
            'first_name' => 'Sample',
            'mc_fee' => '1.61',
            'notify_version' => '3.9',
            'subscr_id' => 'I-3XV47BD5TPRA',
            'payer_status' => 'verified',
            'business' => self::ACCOUNT_EMAIL,
            'verify_sign' => 'AFcWxV21C7fd0v3bYYYRCpSSRl31A.Ex1nYVpXtqIb3Gq0xYTlEuGqlE',
            'payer_email' => 'member@example.org',
            'txn_id' => '61E67681CH3238416',
            'payment_type' => 'instant',
            'last_name' => 'Member',
            'receiver_email' => self::ACCOUNT_EMAIL,
            'payment_fee' => '1.61',
            'receiver_id' => self::MERCHANT_ID,
            'txn_type' => 'subscr_payment',
            'item_name' => 'Monthly dues',
            'mc_currency' => 'USD',
            'residence_country' => 'US',
            'transaction_subject' => 'Monthly dues',
            'payment_gross' => '45.00',
            'ipn_track_id' => 'a2c3d1f0b9e8a',
            'test_ipn' => '1',
        ], ...$changes];
    }

    /**
     * The run's signing key and its certificate, made once.
     *
     * @return array{key: \OpenSSLAsymmetricKey, certificate: string}
     */
    private static function signing(): array
    {
        if (self::$signing === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            if ($key === false) {
                throw new \RuntimeException('No signing key could be made.');
            }
            $request = openssl_csr_new(['commonName' => 'messageverificationcerts.sandbox.paypal.com'], $key, ['digest_alg' => 'sha256']);
            $certificate = $request === false || $request === true ? false : openssl_csr_sign($request, null, $key, 3650, ['digest_alg' => 'sha256']);
            if ($certificate === false || ! openssl_x509_export($certificate, $pem)) {
                throw new \RuntimeException('No signing certificate could be made.');
            }
            self::$signing = ['key' => $key, 'certificate' => $pem];
        }

        return self::$signing;
    }
}
