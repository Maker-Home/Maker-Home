<?php

declare(strict_types=1);

namespace Providers\PayPal;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\ProviderTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * Proves a legacy notification by asking PayPal back (docs/design.md PAY-54 steps 2 and 3, SEC-26), as
 * PayPal documents it: the message is posted back to the confirmation address of the environment in the
 * settings, exactly as it came, after `cmd=_notify-validate&`, and PayPal answers `VERIFIED` or `INVALID`.
 * The address is never one the message names. A message PayPal confirms is then checked as meant for the
 * account in the settings, since a genuine message of another account can be sent here as well.
 *
 * One PayPal does not confirm, and one meant for another account, is refused, and the core discards it
 * and counts it (SEC-28). When PayPal cannot be asked now, or gives another answer, nothing is told, and
 * the message is asked about again later.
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
     * @param  IncomingCall  $call  The call as stored, with its body.
     * @param  PayPalSettings  $settings  The environment and the account.
     * @return CallProof|Refusal Proven, about its subscription; refused; a refusal with code `unavailable`
     *                           when PayPal cannot be asked now.
     *
     * @throws ProviderTimedOut When PayPal cannot be reached in time.
     */
    public function prove(IncomingCall $call, PayPalSettings $settings): CallProof|Refusal
    {
        $notice = LegacyNotice::read($call->body);
        if (is_string($notice)) {
            return CallProof::refused($notice);
        }
        $missing = $settings->legacyRefusal();
        if ($missing !== null) {
            return new Refusal(RefusalCode::Unavailable, $missing, 'The provider cannot confirm a legacy notification until its settings are complete.');
        }
        $answer = $this->api->confirmLegacy($settings->legacyConfirmation(), $call->body);
        if ($answer['status'] === 200 && $answer['word'] === 'INVALID') {
            return CallProof::refused('PayPal did not confirm the message.');
        }
        if ($answer['status'] !== 200 || $answer['word'] !== 'VERIFIED') {
            return new Refusal(RefusalCode::Unavailable, "PayPal gave no confirmation of the message (status {$answer['status']}).", 'The payment company could not be asked now.');
        }
        if (! $notice->meantFor($settings)) {
            return CallProof::refused('PayPal confirmed the message, and it was meant for another account than the one in the settings.');
        }

        return CallProof::proven($notice->recordKey);
    }
}
