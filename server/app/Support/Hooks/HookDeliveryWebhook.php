<?php

declare(strict_types=1);

namespace App\Support\Hooks;

use App\Http\Resources\Hooks\HookDelivery;
use App\Support\Contract\OutgoingWebhook;

/**
 * The delivery of a hook to an outgoing webhook's address, as the contract describes it to a receiver
 * (docs/design.md INT-7, INT-8, SEC-65): its two headers, from {@see WebhookSignature}, and its body,
 * {@see HookDelivery}. The hooks part declares it; the contract's `webhooks.hookDelivery` is written
 * from it.
 */
final class HookDeliveryWebhook
{
    /**
     * The declaration.
     */
    public static function declaration(): OutgoingWebhook
    {
        return new OutgoingWebhook(
            name: 'hookDelivery',
            operationId: 'deliverHook',
            tag: 'hooks',
            summary: 'A hook delivered to an outgoing webhook\'s address',
            description: 'The server sends each hook a subscription chose to that subscription\'s address, after the change behind it is committed. A delivery carries the hook\'s ids and the names of the fields that changed, and never a value of the record: a receiver reads the details through the API with its own key, under that key\'s permissions. A delivery carries no etag, which is a field of answers alone. Delivery is at least once, and a failed delivery is retried with increasing delays, so a receiver must cope with seeing the same hook id twice. Each delivery is signed with the subscription\'s secret over the time and the body, so that the receiver can prove where it came from and refuse an old one. The server checks the receiver\'s certificate, calls no private address and follows no redirect. INT-7, INT-8, SEC-65.',
            headers: [
                WebhookSignature::TIMESTAMP_HEADER => [
                    'description' => 'When the delivery was signed, in UTC, ISO 8601. A receiver refuses one that is old.',
                    'schema' => ['type' => 'string', 'format' => 'date-time'],
                ],
                WebhookSignature::SIGNATURE_HEADER => [
                    'description' => 'The lowercase hexadecimal HMAC-SHA-256, keyed with the subscription\'s signing secret, of the MH-Timestamp value, a full stop, and the body exactly as sent.',
                    'schema' => ['type' => 'string', 'pattern' => '^[0-9a-f]{64}$'],
                ],
            ],
            body: HookDelivery::class,
            answered: 'Any answer in the 200s marks the delivery as delivered. Any other answer, or none in time, is a failure and is retried.',
        );
    }
}
