<?php

declare(strict_types=1);

namespace Plugins\PayPal;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * Proves a legacy notification by asking PayPal back (docs/design.md PAY-54 steps 2 and 3, SEC-26), as
 * PayPal documents it: the message is posted back to the confirmation address of the environment in the
 * settings, exactly as it came, after `cmd=_notify-validate&`, and PayPal answers `VERIFIED` or `INVALID`.
 * The address is never one the message names.
 *
 * One PayPal does not confirm is refused, and the core discards it and counts it against the address it
 * came from (SEC-28). One PayPal confirms is proven, named by the sender's id of its own
 * ({@see LegacyNotice::eventId()}), so one posted again is set aside. That holds for a message
 * meant for another account as well: anyone can have PayPal send their own account's messages here, and
 * a refusal would count them against PayPal's own address, which every account's messages come from, so
 * the account's own would be turned away (R204). Such a message is processed to nothing, which
 * {@see PayPalPayments::handle()} decides. When PayPal cannot be asked now, or gives another answer,
 * nothing is told, and the message is asked about again later.
 */
final readonly class LegacyConfirmation
{
    /**
     * @param  PayPalApi  $api  Posts the message back.
     */
    public function __construct(private PayPalApi $api) {}

    /**
     * Prove a stored legacy notification.
     *
     * @param  IncomingWebhook  $call  The call as stored, with its body.
     * @param  PayPalSettings  $settings  The environment and the account.
     * @return WebhookVerification|Refusal Proven, about its subscription and named by its sender's id; refused when
     *                                     PayPal does not confirm it; a refusal with code `unavailable` when PayPal
     *                                     cannot be asked now.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     */
    public function prove(IncomingWebhook $call, PayPalSettings $settings): WebhookVerification|Refusal
    {
        $notice = LegacyNotice::read($call->body);
        if (is_string($notice)) {
            return WebhookVerification::refused($notice);
        }
        $missing = $settings->legacyRefusal();
        if ($missing !== null) {
            return new Refusal(RefusalCode::Unavailable, $missing, 'The plugin cannot confirm a legacy notification until its settings are complete.');
        }
        $answer = $this->api->confirmLegacy($settings->legacyConfirmation(), $call->body);
        if ($answer['status'] === 200 && $answer['word'] === 'INVALID') {
            return WebhookVerification::refused('PayPal did not confirm the message.');
        }
        if ($answer['status'] !== 200 || $answer['word'] !== 'VERIFIED') {
            return new Refusal(RefusalCode::Unavailable, "PayPal gave no confirmation of the message (status {$answer['status']}).", 'The payment company could not be asked now.');
        }

        return WebhookVerification::verified($notice->recordKey, null, $notice->eventId());
    }
}
