<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\ProviderIdFields;
use App\Contracts\Capabilities\WebhookReceiver;

/**
 * How what a payment plugin keeps of an incoming call is read for the card check (docs/design.md PAY-1,
 * R317, INT-9, R350), in the reading for any text that is not a payer's entry ({@see PaymentCardDigits::otherText()}).
 *
 * What is kept of a form-encoded call, the whole form as it came, is read field by field: each name and
 * each value is decoded as a form writes it and judged alone, so a number of one field is never read
 * across into the next. The values of the fields the receiver names as its payment company's own ids
 * ({@see ProviderIdFields}) are set apart, as R317 sets such an id apart; their names are still read. Any
 * other kept text is judged whole. A receiver whose list cannot be had sets nothing apart, so the check
 * is never laxer than it says.
 */
final class KeptCallCardCheck
{
    /**
     * Whether what is kept of a call could hold a card's number.
     *
     * @param  string  $kept  What the receiver keeps of the call.
     * @param  IncomingWebhook  $call  The call as it arrived, whose type says whether what is kept is a form.
     * @param  WebhookReceiver  $receiver  The receiver, which may name its company's id fields.
     */
    public static function holds(#[\SensitiveParameter] string $kept, IncomingWebhook $call, WebhookReceiver $receiver): bool
    {
        $check = PaymentCardDigits::otherText();
        if (! str_starts_with(strtolower(trim((string) $call->contentType)), 'application/x-www-form-urlencoded')) {
            return $check->holds($kept);
        }
        $apart = self::providerIdFields($receiver);
        foreach (explode('&', $kept) as $pair) {
            [$name, $value] = [...explode('=', $pair, 2), ''];
            $name = urldecode($name);
            if ($check->holds($name) || (! in_array($name, $apart, true) && $check->holds(urldecode($value)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The fields a receiver sets apart; none where it names none, or its list cannot be had.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     * @return list<string>
     */
    private static function providerIdFields(WebhookReceiver $receiver): array
    {
        if (! $receiver instanceof ProviderIdFields) {
            return [];
        }
        try {
            return $receiver->providerIdFields();
        } catch (\Throwable) {
            return [];
        }
    }
}
