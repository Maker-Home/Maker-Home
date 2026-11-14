<?php

declare(strict_types=1);

namespace Plugins\Square\Tests;

use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Support\Integrations\MemoryPluginCache;
use Plugins\Square\NotificationProof;
use Plugins\Square\NotificationReport;
use Plugins\Square\SquareApi;
use Plugins\Square\SquarePlugin;
use Plugins\Square\SquareReading;
use Plugins\Square\SquareTerms;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\Integrations\MovingClock;

/**
 * The Square plugin as a test drives it: made as the registry makes it, with complete settings unless
 * a test changes them, its memory and its clock its own, and Square's API recorded; and notifications
 * signed as Square signs them.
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

    /** The plugin's own memory, which a test may lose. */
    public MemoryPluginCache $cache;

    /**
     * Everything the plugin is given, fresh.
     */
    public function __construct()
    {
        $this->clock = new MovingClock(new \DateTimeImmutable('@'.self::START));
        $this->square = new RecordedSquare($this->clock);
        $this->cache = new MemoryPluginCache($this->clock);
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
            'registerLocationIds' => RecordedSquare::STORE.', '.RecordedSquare::LOCATION,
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

        return new SquarePlugin(
            new PluginContext('Square', new PluginSettings($settings), new MemoryPluginStore, $this->cache),
            $api,
            new NotificationProof,
            new SquareReading($api),
            new NotificationReport,
            $this->clock,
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
     * A call as it is stored: its body and its type, and no headers.
     *
     * @param  IncomingCall  $call  The call as it arrived.
     */
    public static function stored(IncomingCall $call): IncomingCall
    {
        return new IncomingCall($call->body, $call->contentType, [], $call->receivedAt);
    }
}
