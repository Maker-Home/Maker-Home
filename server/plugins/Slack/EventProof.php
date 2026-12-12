<?php

declare(strict_types=1);

namespace Plugins\Slack;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * Proves a call Slack posted to the app (docs/design.md SEC-26), as Slack documents it: the call carries
 * `X-Slack-Request-Timestamp`, the seconds since the epoch when Slack sent it, and `X-Slack-Signature`,
 * `v0=` and the hexadecimal HMAC-SHA256, under the app's signing secret, of `v0:<timestamp>:<body>` with
 * the body exactly as it arrived. A timestamp more than five minutes from the call's arrival, either way,
 * is refused, so a recorded call cannot be played again later; the signatures are compared in constant
 * time. Nothing of the call is fetched to prove it.
 *
 * A call that fails is refused with a reason that carries nothing of it. When the settings are not
 * complete nothing can be told, and the answer is a refusal with code `unavailable`, so Slack sends the
 * call again later.
 */
final readonly class EventProof
{
    /** The version of the signature, which leads both the string signed and the header. */
    public const string VERSION = 'v0';

    /** How far the timestamp may be from the call's arrival, either way, in seconds. */
    public const int WINDOW_SECONDS = 300;

    /**
     * Prove a call as it arrived.
     *
     * @param  IncomingWebhook  $call  The call, with its headers.
     * @param  SlackSettings  $settings  The signing secret.
     * @return true|WebhookVerification|Refusal True when it is Slack's; a refused proof saying why; a refusal with
     *                                          code `unavailable` when it cannot be told now.
     */
    public function prove(IncomingWebhook $call, SlackSettings $settings): true|WebhookVerification|Refusal
    {
        $missing = $settings->eventRefusal();
        if ($missing !== null) {
            return new Refusal(RefusalCode::Unavailable, $missing, 'The plugin cannot prove a call until its settings are complete.');
        }
        $timestamp = $call->header('X-Slack-Request-Timestamp');
        $signature = $call->header('X-Slack-Signature');
        if ($timestamp === null || $signature === null) {
            return WebhookVerification::refused('The call carries no signature of Slack\'s.');
        }
        if (preg_match('/^\d{1,12}$/', $timestamp) !== 1) {
            return WebhookVerification::refused('The call does not say readably when it was sent.');
        }
        if (abs($call->receivedAt->getTimestamp() - (int) $timestamp) > self::WINDOW_SECONDS) {
            return WebhookVerification::refused('The call was not sent recently.');
        }
        if (! hash_equals(self::signature((string) $settings->signingSecret, $timestamp, $call->body), $signature)) {
            return WebhookVerification::refused('The call\'s signature does not verify under the signing secret in the settings.');
        }

        return true;
    }

    /**
     * The signature Slack gives a call, as its header carries it.
     *
     * @param  string  $secret  The signing secret.
     * @param  string  $timestamp  The call's timestamp, as its header carries it.
     * @param  string  $body  The body, exactly as sent.
     */
    public static function signature(#[\SensitiveParameter] string $secret, string $timestamp, #[\SensitiveParameter] string $body): string
    {
        return self::VERSION.'='.hash_hmac('sha256', self::VERSION.':'.$timestamp.':'.$body, $secret);
    }
}
