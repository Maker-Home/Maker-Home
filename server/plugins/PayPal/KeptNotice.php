<?php

declare(strict_types=1);

namespace Plugins\PayPal;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Support\IncomingWebhooks\KeptFields;

/**
 * What is kept of a notification PayPal posted (docs/design.md PAY-1, PAY-3, LOG-3), by its type, as this
 * plugin's processing tells them apart.
 *
 * A signed notification keeps only what its processing reads ({@see SignedNotice}): its id, its event's
 * type and when it was made, and of its resource its id, where it stands, its times, the system's
 * reference, its amount, the bank's response and advice codes of a capture's processor response (and
 * none of its address or security code checks), the link to the capture a refund gives back from, and of a dispute its id, the
 * charge it disputes, its amount and its outcome. A notification of PayPal's carries the payer's name and
 * address, and none of that is kept.
 *
 * A legacy notification is confirmed by sending it back to PayPal byte for byte
 * ({@see LegacyConfirmation}), so it is kept whole. It is a form of a subscription's payment and carries
 * no card: PayPal sends the payer's name and email address and no card's details in it. Its receipt id,
 * which PayPal writes in groups of digits, is set apart from the card check as PayPal's own id
 * ({@see PayPalPayments::companyIdFields()}), and every other value is held to the check alone. A call
 * that carries PayPal's signature is kept as a signed one, whatever its type, so no form's payer name or
 * address is kept whole on a signature's word.
 */
final readonly class KeptNotice
{
    /** What is kept of a signed notification. */
    private const array SIGNED = [
        'id', 'event_type', 'create_time',
        'resource' => [
            'id', 'status', 'custom_id', 'create_time', 'update_time', 'dispute_id',
            'amount' => ['currency_code', 'value'],
            'dispute_amount' => ['currency_code', 'value'],
            'dispute_outcome' => ['outcome_code'],
            'processor_response' => ['response_code', 'payment_advice_code'],
            'links[]' => ['rel', 'href'],
            'disputed_transactions[]' => ['seller_transaction_id'],
        ],
    ];

    /**
     * What is kept of a notification: a legacy one whole, the fields a signed one's processing reads.
     *
     * @param  IncomingWebhook  $call  The call as it arrived, proven or to be asked back.
     * @param  bool  $legacy  Whether it is a legacy notification, as the plugin's one decider says; any
     *                        other call is kept as a signed one is, whatever its type.
     *
     * @throws \JsonException When what is kept cannot be written, which a value read from JSON always can.
     */
    public static function of(IncomingWebhook $call, bool $legacy): string
    {
        if ($legacy) {
            return $call->body;
        }

        return KeptFields::ofJson($call->body, self::SIGNED);
    }
}
