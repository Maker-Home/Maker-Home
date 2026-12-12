<?php

declare(strict_types=1);

namespace Plugins\Square;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * Proves a notification Square posted (docs/design.md SEC-26), as Square documents it: the header
 * `x-square-hmacsha256-signature` carries the base64 of the HMAC-SHA256, under the webhook
 * subscription's signature key, of the subscription's notification address followed by the body exactly
 * as it arrived. The address is the one in the settings, as Square holds it, and never one read from the
 * call. The signatures are compared in constant time, and nothing is fetched.
 *
 * The signature covers no time of its own, so the time a notification was made, in its signed body, must
 * be recent: Square retries a notification for up to a day after it was made, so one made more than a
 * little over a day before it arrives, or more than a few minutes after, is refused. A copy sent again
 * within that window carries the same event id, and the door takes it once.
 *
 * When the settings are not complete nothing can be told, and the answer is a refusal with code
 * `unavailable`, so Square sends the notification again later.
 */
final readonly class NotificationProof
{
    /** The header the signature is in. */
    public const string HEADER = 'x-square-hmacsha256-signature';

    /** How long before its arrival a notification may have been made, in seconds: Square's day of retries and two hours more. */
    public const int MADE_WITHIN_SECONDS = 93_600;

    /** How long after its arrival a notification may say it was made, in seconds, for clocks that differ. */
    public const int AHEAD_SECONDS = 300;

    /**
     * Prove a notification as it arrived.
     *
     * @param  IncomingWebhook  $call  The call, with its headers.
     * @param  SquareSettings  $settings  The signature key and the notification address.
     * @return SquareNotification|WebhookVerification|Refusal The notification, when it is Square's; a refused proof
     *                                                        saying why; a refusal with code `unavailable` when it
     *                                                        cannot be told now.
     */
    public function prove(IncomingWebhook $call, SquareSettings $settings): SquareNotification|WebhookVerification|Refusal
    {
        $missing = $settings->notificationRefusal();
        if ($missing !== null) {
            return new Refusal(RefusalCode::Unavailable, $missing, 'The plugin cannot prove a call until its settings are complete.');
        }
        $signature = $call->header(self::HEADER);
        if ($signature === null || $signature === '') {
            return WebhookVerification::refused('The call carries no signature of Square\'s.');
        }
        if (! hash_equals(self::signature((string) $settings->signatureKey, (string) $settings->notificationUrl, $call->body), $signature)) {
            return WebhookVerification::refused('The call\'s signature does not verify under the signature key and the notification address in the settings.');
        }
        $notification = SquareNotification::read($call->body);
        if (is_string($notification)) {
            return WebhookVerification::refused($notification);
        }
        $age = $call->receivedAt->getTimestamp() - $notification->createdAt->getTimestamp();
        if ($age > self::MADE_WITHIN_SECONDS || $age < -self::AHEAD_SECONDS) {
            return WebhookVerification::refused('The notification was not created recently.');
        }

        return $notification;
    }

    /**
     * The signature Square gives a notification, as its header carries it.
     *
     * @param  string  $key  The subscription's signature key.
     * @param  string  $notificationUrl  The subscription's notification address.
     * @param  string  $body  The body, exactly as sent.
     */
    public static function signature(#[\SensitiveParameter] string $key, string $notificationUrl, #[\SensitiveParameter] string $body): string
    {
        return base64_encode(hash_hmac('sha256', $notificationUrl.$body, $key, true));
    }
}
