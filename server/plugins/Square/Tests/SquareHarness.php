<?php

declare(strict_types=1);

namespace Plugins\Square\Tests;

use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Support\Integrations\MemoryPluginCache;
use Plugins\Square\KeptNotification;
use Plugins\Square\NotificationProof;
use Plugins\Square\NotificationReport;
use Plugins\Square\SquareApi;
use Plugins\Square\SquarePlugin;
use Plugins\Square\SquareReading;
use Plugins\Square\SquareSdk;
use Plugins\Square\SquareTerms;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\Integrations\MovingClock;
use Tests\Support\MemoryLogger;

/**
 * The Square plugin as a test drives it: made as the registry makes it, with complete settings unless
 * a test changes them, its store, its memory and its clock its own, the store lasting while the memory
 * may be lost, Square's API recorded, and the waits between two tries kept rather than waited; and
 * notifications signed as Square signs them.
 */
final class SquareHarness
{
    /** The signature key, which a test looks for where it must not be. */
    public const string SIGNATURE_KEY = 'RecordedSignatureKey_0123456789abcdef';

    /** The notification address of the webhook subscription. */
    public const string NOTIFICATION_URL = 'https://server.example.org/api/v1/plugins/squarePluginId/incomingWebhooks';

    /** The time the world starts at. */
    public const int START = 1_800_000_000;

    /** The clock everything reads. */
    public readonly MovingClock $clock;

    /** Square's API, recorded. */
    public readonly RecordedSquare $square;

    /** The plugin's own store, which lasts as the core's does. */
    public readonly MemoryPluginStore $store;

    /** The plugin's own memory, which a test may lose. */
    public MemoryPluginCache $cache;

    /** The log the plugin writes, which a test reads. */
    public readonly MemoryLogger $log;

    /** @var \ArrayObject<int, int> The waits the SDK asked for between two tries, in microseconds, none waited. */
    public readonly \ArrayObject $waits;

    /**
     * Everything the plugin is given, fresh.
     */
    public function __construct()
    {
        $this->clock = new MovingClock(new \DateTimeImmutable('@'.self::START));
        $this->square = new RecordedSquare($this->clock);
        $this->store = new MemoryPluginStore;
        $this->cache = new MemoryPluginCache($this->clock);
        $this->log = new MemoryLogger;
        $this->waits = new \ArrayObject;
    }

    /**
     * Lose everything the plugin's memory held, as the memory may at any moment.
     */
    public function loseMemory(): void
    {
        $this->cache = new MemoryPluginCache($this->clock);
    }

    /**
     * Complete settings, as an admin saves them.
     *
     * @return array<string, string|bool>
     */
    public static function settings(): array
    {
        return [
            'accessToken' => RecordedSquare::TOKEN,
            'applicationId' => RecordedSquare::APPLICATION_ID,
            'locationId' => RecordedSquare::LOCATION,
            'sandbox' => false,
            'signatureKey' => self::SIGNATURE_KEY,
            'notificationUrl' => self::NOTIFICATION_URL,
            'registerLocationIds' => RecordedSquare::REGISTER_LOCATION.', '.RecordedSquare::LOCATION,
        ];
    }

    /**
     * The plugin, with the settings changed as given: a null value is a setting left unset.
     *
     * @param  array<string, string|bool|null>  $changes  The settings to change.
     */
    public function plugin(array $changes = []): SquarePlugin
    {
        $settings = array_filter([...self::settings(), ...$changes], static fn (string|bool|null $value): bool => $value !== null);
        $api = new SquareApi($this->square->http);
        $waits = $this->waits;

        return new SquarePlugin(
            new PluginContext('Square', new PluginSettings($settings), $this->store, $this->cache),
            new SquareSdk($this->square->http, null, static function (int $microseconds) use ($waits): void {
                $waits->append($microseconds);
            }),
            new NotificationProof,
            new SquareReading($api),
            new NotificationReport,
            $this->clock,
            $this->log,
        );
    }

    /**
     * A notification's body, as Square's webhooks reference documents it.
     *
     * @param  string  $type  Its type, such as payment.updated.
     * @param  string  $objectType  The type of its object, such as payment.
     * @param  array<string, mixed>  $object  The object.
     * @param  string  $eventId  Its event id.
     * @param  \DateTimeImmutable  $createdAt  When Square made it.
     */
    public static function notification(string $type, string $objectType, array $object, string $eventId, \DateTimeImmutable $createdAt): string
    {
        $id = $object['id'] ?? null;

        return (string) json_encode([
            'merchant_id' => 'MRECORDED01',
            'location_id' => RecordedSquare::LOCATION,
            'type' => $type,
            'event_id' => $eventId,
            'created_at' => SquareTerms::timeText($createdAt),
            'data' => ['type' => $objectType, 'id' => is_string($id) ? $id : 'object', 'object' => [$objectType => $object]],
        ], JSON_UNESCAPED_SLASHES);
    }

    /**
     * A payment as Square's notification carries it, with the card it was taken with as Square's
     * reference shows it: the card's first six digits, its fingerprint, the cardholder's name, a billing
     * address and the result of the security code's check, beside the display hints.
     *
     * @param  array<string, mixed>  $payment  The payment.
     * @return array<string, mixed>
     */
    public static function withCardAsSent(array $payment): array
    {
        return [
            ...$payment,
            'card_details' => [
                'status' => 'CAPTURED',
                'card' => ['card_brand' => 'VISA', 'last_4' => '1111', 'fingerprint' => 'sq-1-NeverKeptFingerprintOfTheCard', 'bin' => '411111', 'cardholder_name' => 'Sample Cardholder', 'card_type' => 'CREDIT'],
                'cvv_status' => 'CVV_ACCEPTED',
                'avs_status' => 'AVS_ACCEPTED',
                'entry_method' => 'KEYED',
            ],
            'billing_address' => ['address_line_1' => '1 Sample Street', 'locality' => 'Sampletown', 'postal_code' => '00000'],
        ];
    }

    /**
     * The details of the card {@see withCardAsSent()} adds, as the call writes them, which what is kept of
     * it never holds.
     *
     * @return list<string>
     */
    public static function neverKept(): array
    {
        return ['"411111"', 'sq-1-NeverKeptFingerprintOfTheCard', 'Sample Cardholder', '1 Sample Street', 'CVV_ACCEPTED'];
    }

    /**
     * A call as it arrives at the door, with the headers Square sends, signed as Square signs it.
     *
     * @param  string  $body  The body.
     * @param  \DateTimeImmutable  $arrivedAt  When it arrives.
     * @param  ?string  $key  The key it is signed with; the subscription's when null.
     * @param  ?string  $address  The address it is signed for; the subscription's when null.
     */
    public static function call(string $body, \DateTimeImmutable $arrivedAt, ?string $key = null, ?string $address = null): IncomingCall
    {
        return new IncomingCall($body, 'application/json', [
            NotificationProof::HEADER => NotificationProof::signature($key ?? self::SIGNATURE_KEY, $address ?? self::NOTIFICATION_URL, $body),
            'user-agent' => 'Square Connect v2',
        ], $arrivedAt);
    }

    /**
     * A call as it is stored: what is kept of its body, its type, and no headers.
     *
     * @param  IncomingCall  $call  The call as it arrived.
     */
    public static function stored(IncomingCall $call): IncomingCall
    {
        return new IncomingCall(KeptNotification::of($call), $call->contentType, [], $call->receivedAt);
    }
}
