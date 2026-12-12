<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\WebhookVerificationStatus;

/**
 * What a receiver found when it verified a webhook (docs/design.md SEC-26, PAY-54), and the record the
 * webhook is about: the key its webhooks are ordered and held by. The key is the plugin's own, such as the
 * id of a subscription at the outside system; a webhook that is about no one record names itself. A
 * verified webhook may carry the short response the door answers it with ({@see WebhookResponse}); every
 * other is answered with no body. A verified webhook may also carry the sender's own id for its event, read
 * from the verified webhook where its sender gives one: a webhook that arrives again with that id, the
 * sender's retry or a recorded webhook played again inside its window, is answered as taken and is neither
 * stored nor worked again. A webhook to be verified with its sender may say that its signature verified
 * though its sender is still to be asked, as a subscription confirmation that is signed does: the door
 * stores such a webhook whatever the count of unverified webhooks from its address, since it has verified
 * itself as far as it can (R204).
 */
final readonly class WebhookVerification
{
    /** The most characters a record's key has. */
    public const int RECORD_KEY_MAX_LENGTH = 200;

    /** The most characters a sender's id for an event has. */
    public const int EVENT_ID_MAX_LENGTH = 200;

    /**
     * @param  WebhookVerificationStatus  $status  What it found.
     * @param  ?string  $recordKey  The record the webhook is about; given unless the webhook is refused.
     * @param  ?string  $reason  Why it was refused, in words that carry nothing of the webhook.
     * @param  ?WebhookResponse  $response  What the door answers a verified webhook with; null for no body.
     * @param  ?string  $eventId  The sender's own id for a verified webhook's event; null where it gives none.
     * @param  bool  $signed  For a webhook to be verified with its sender: whether its signature verified.
     *
     * @throws PluginNonsense When a key is missing, empty or too long, a refusal gives no reason, or an
     *                        event's id is empty or too long.
     */
    private function __construct(
        public WebhookVerificationStatus $status,
        public ?string $recordKey,
        public ?string $reason,
        public ?WebhookResponse $response = null,
        public ?string $eventId = null,
        public bool $signed = false,
    ) {
        if ($eventId !== null && (trim($eventId) === '' || mb_strlen($eventId) > self::EVENT_ID_MAX_LENGTH)) {
            throw new PluginNonsense('A sender\'s id for an event has 1 to '.self::EVENT_ID_MAX_LENGTH.' characters.');
        }
        if ($status === WebhookVerificationStatus::Refused) {
            if ($reason === null || trim($reason) === '') {
                throw new PluginNonsense('A refused webhook says why.');
            }

            return;
        }
        if ($recordKey === null || trim($recordKey) === '' || mb_strlen($recordKey) > self::RECORD_KEY_MAX_LENGTH) {
            throw new PluginNonsense('A webhook that is not refused names its record in 1 to '.self::RECORD_KEY_MAX_LENGTH.' characters.');
        }
    }

    /**
     * The webhook is genuine.
     *
     * @param  string  $recordKey  The record it is about.
     * @param  ?string  $responseBody  The body the door is to respond with, when its sender reads the
     *                                 response and the receiver declares that it responds so: 1 to
     *                                 {@see WebhookResponse::MAX_LENGTH} printable ASCII characters; null for
     *                                 the usual response, with no body.
     * @param  ?string  $eventId  The sender's own id for the webhook's event, the same each time it sends
     *                            that webhook, read from the verified webhook; null where the sender gives none.
     * @param  string  $responseType  The type the response is sent as, one of {@see WebhookResponse::TYPES}:
     *                                plain text unless the sender reads another.
     *
     * @throws PluginNonsense When the body is not such a text, its type is not one of the list, or the id
     *                        is empty or too long.
     */
    public static function verified(string $recordKey, ?string $responseBody = null, ?string $eventId = null, string $responseType = WebhookResponse::CONTENT_TYPE): self
    {
        return new self(WebhookVerificationStatus::Verified, $recordKey, null, $responseBody === null ? null : new WebhookResponse($responseBody, $responseType), $eventId);
    }

    /**
     * The webhook can be verified only by asking its sender. The key is read from a webhook nobody has
     * verified yet, so a key that is empty or too long is the caller's doing, not the plugin's: the webhook
     * is refused, and is no fault of the plugin's (SEC-26).
     *
     * @param  string  $recordKey  The record it says it is about, read from the unverified webhook.
     * @param  bool  $signed  Whether the webhook's signature verified, its sender being still to be asked.
     */
    public static function verifyWithSender(string $recordKey, bool $signed = false): self
    {
        if (trim($recordKey) === '' || mb_strlen($recordKey) > self::RECORD_KEY_MAX_LENGTH) {
            return self::refused('It names no record in 1 to '.self::RECORD_KEY_MAX_LENGTH.' characters.');
        }

        return new self(WebhookVerificationStatus::VerifyWithSender, $recordKey, null, null, null, $signed);
    }

    /**
     * The webhook is not genuine.
     *
     * @param  string  $reason  Why, in words that carry nothing of the webhook.
     */
    public static function refused(string $reason): self
    {
        return new self(WebhookVerificationStatus::Refused, null, $reason);
    }
}
