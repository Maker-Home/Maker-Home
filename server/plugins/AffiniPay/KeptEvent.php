<?php

declare(strict_types=1);

namespace Plugins\AffiniPay;

use App\Contracts\Capabilities\IncomingCall;
use App\Support\IncomingWebhooks\KeptFields;

/**
 * What is kept of an event the gateway posted (docs/design.md PAY-1, PAY-3, LOG-3): only what this
 * plugin reads of it when it asks the gateway back and when it processes it ({@see GatewayEvent},
 * {@see GatewayRecords}). That is the event's id, its type and when it was made, and of the record it is
 * about its id and type, the charge a refund gives back from, where it stands, its amount and currency,
 * its failure's code, its times, the system's reference the plugin put in it, and for a saved card the
 * display hints a saved method may carry: its brand, its expiry, and of its masked number the last four
 * digits alone.
 *
 * The gateway's events about a transaction carry the method it was taken with: the masked number, its
 * expiry, the cardholder's name, address and postal code, and in its reference's example a masked
 * security code. None of that is kept.
 */
final readonly class KeptEvent
{
    /** What is kept of an event. */
    private const array EVENT = [
        'id', 'type', 'created',
        'data' => [
            'id', 'type', 'charge_id', 'status', 'auto_capture', 'failure_code', 'amount', 'currency',
            'created', 'modified', 'completion_timestamp', 'card_type', 'exp_month', 'exp_year', 'number',
            'data' => [GatewayEvent::REFERENCE_KEY],
        ],
    ];

    /**
     * What is kept of an event, as JSON of the shape the gateway posts, a saved card's masked number cut
     * to its last four digits.
     *
     * @param  IncomingCall  $call  The call as it arrived, to be asked back.
     *
     * @throws \JsonException When what is kept cannot be written, which a value read from JSON always can.
     */
    public static function of(IncomingCall $call): string
    {
        $decoded = json_decode($call->body, true, 64);

        return self::ofRecord(is_array($decoded) ? $decoded : []);
    }

    /**
     * What is kept of an event read as a record, such as the gateway's own copy of it, as JSON of the
     * same shape, so the copy can be compared with what was kept of the call.
     *
     * @param  array<array-key, mixed>  $event  The event.
     *
     * @throws \JsonException When what is kept cannot be written, which a value read from JSON always can.
     */
    public static function ofRecord(array $event): string
    {
        $kept = KeptFields::pick($event, self::EVENT);
        $data = $kept['data'] ?? null;
        if (is_array($data) && array_key_exists('number', $data)) {
            $number = $data['number'];
            $data['number'] = is_string($number) && preg_match('/(\d{4})$/', $number, $match) === 1 ? $match[1] : null;
            $kept['data'] = $data;
        }

        return KeptFields::encode($kept);
    }
}
