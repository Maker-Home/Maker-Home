<?php

declare(strict_types=1);

namespace Plugins\AffiniPay;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Support\Integrations\PaymentCardDigits;

/**
 * What is kept of an event the gateway posted (docs/design.md INT-9, R351, PAY-1, PAY-3, LOG-3): its id
 * and its type, and nothing else. Asking back reads the event from the gateway by that id, and
 * processing reads it again and reports from the gateway's copy, never from the caller's
 * ({@see AffiniPayPlugin::verifyWithSender()}, {@see AffiniPayPlugin::handle()}); so nothing a caller wrote of the
 * record, of the method it was taken with or of its time is ever kept or reported.
 *
 * An id and a type are held to the forms the plugin takes at the door: an id of letters, digits, dashes
 * and underscores that cannot be read as a card's number, and a type of lower case words joined by dots.
 * A call whose id or type is not of its form is refused at the door, so what is kept never fails the
 * card check and no other value of a body is ever written.
 */
final readonly class KeptEvent
{
    /** What an event's id looks like, to its very end. */
    private const string ID = '/^[A-Za-z0-9_-]{1,100}\z/';

    /** What an event's type looks like, to its very end. */
    private const string TYPE = '/^[a-z_]+(\.[a-z_]+){1,3}\z/';

    /**
     * @param  string  $id  The event's id at the gateway.
     * @param  string  $type  Its type, such as transaction.completed.
     */
    private function __construct(
        public string $id,
        public string $type,
    ) {}

    /**
     * The id and the type of an event as JSON gives it, each of its form; null when it gives none such.
     *
     * @param  string  $json  The event as it came, or as it was kept.
     */
    public static function read(string $json): ?self
    {
        try {
            $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($decoded) ? self::ofRecord($decoded) : null;
    }

    /**
     * The id and the type of an event read as a record, each of its form; null when it gives none such.
     *
     * @param  array<array-key, mixed>  $event  The event.
     */
    public static function ofRecord(array $event): ?self
    {
        $id = $event['id'] ?? null;
        $type = $event['type'] ?? null;
        if (! is_string($id) || preg_match(self::ID, $id) !== 1 || PaymentCardDigits::otherText()->holds($id)
            || ! is_string($type) || preg_match(self::TYPE, $type) !== 1) {
            return null;
        }

        return new self($id, $type);
    }

    /**
     * What is kept of a call: its event's id and type, as JSON; an empty object for a call that names
     * none, which the door refused already and asking back refuses.
     *
     * @param  IncomingWebhook  $call  The call as it arrived, to be asked back.
     *
     * @throws \JsonException Never: an id and a type of their forms are always written.
     */
    public static function of(IncomingWebhook $call): string
    {
        $event = self::read($call->body);

        return $event === null ? '{}' : json_encode(['id' => $event->id, 'type' => $event->type], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
