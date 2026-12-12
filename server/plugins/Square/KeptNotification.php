<?php

declare(strict_types=1);

namespace Plugins\Square;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Support\IncomingWebhooks\KeptFields;

/**
 * What is kept of a notification Square posted (docs/design.md PAY-1, PAY-3, LOG-3): only what this
 * plugin's processing reads ({@see SquareNotification}, {@see NotificationReport}). That is the
 * notification's type, its event's id and when it was made; its object's type and id; and of the object,
 * where it stands, its amount, the system's reference and the application that took it, the payment a
 * refund or a dispute names, its times, the codes of its errors, and for a card on file its id, its
 * customer's and the display hints a saved method may carry.
 *
 * Square's notification of a payment carries the card it was taken with (its first six digits, its last
 * four, its expiry and a fingerprint), and one of a card on file the cardholder's name and billing
 * address. None of that is kept: of a payment's card nothing but the codes of its errors, and of a card
 * on file only its brand, its last four digits and its expiry.
 */
final readonly class KeptNotification
{
    /** What is kept of the object a notification carries, whatever its type. */
    private const array OBJECT = [
        'id', 'status', 'state', 'reference_id', 'payment_id', 'customer_id', 'created_at', 'updated_at',
        'card_brand', 'last_4', 'exp_month', 'exp_year',
        'amount_money' => ['amount', 'currency'],
        'application_details' => ['application_id'],
        'disputed_payment' => ['payment_id'],
        'card_details' => ['errors[]' => ['code']],
        'errors[]' => ['code'],
    ];

    /**
     * What is kept of a notification, as JSON of the shape Square sends.
     *
     * @param  IncomingWebhook  $call  The call as it arrived, proven.
     *
     * @throws \JsonException When what is kept cannot be written, which a value read from JSON always can.
     */
    public static function of(IncomingWebhook $call): string
    {
        $data = json_decode($call->body, true, 32);
        $inner = is_array($data) ? SquareTerms::part($data, 'data') : [];
        $objectType = SquareTerms::text($inner, 'type');
        $kept = KeptFields::pick(is_array($data) ? $data : [], ['type', 'event_id', 'created_at', 'data' => ['type', 'id']]);
        if ($objectType !== null && preg_match('/^[a-z_]{1,60}$/', $objectType) === 1) {
            $object = SquareTerms::part(SquareTerms::part($inner, 'object'), $objectType);
            $kept['data'] = [...(is_array($kept['data'] ?? null) ? $kept['data'] : []), 'object' => [$objectType => KeptFields::pick($object, self::OBJECT)]];
        }

        return KeptFields::encode($kept);
    }
}
