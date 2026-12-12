<?php

declare(strict_types=1);

namespace Plugins\Twilio;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\WebhookVerification;

/**
 * Proves a call Twilio posted (docs/design.md SEC-26), as Twilio's page on its security documents it.
 * The string signed is the address as it was given to Twilio, with its port where it has one and without
 * its fragment, which Twilio does not sign, followed by every field of the form, sorted by name in byte
 * order, each name and its value joined with nothing between. The signature is the Base64 of the HMAC of
 * that string, under the account's primary token, with SHA-1, and arrives in `X-Twilio-Signature`.
 *
 * The address is the setting `callAddress` and never one built from the request, since a proxy in front
 * changes what the server sees, and SEC-26 reads nothing of the call to prove it. Every field received
 * is signed over, never a fixed list, since Twilio adds fields without notice.
 *
 * Where the account has a signing key of its own for the address, the call also carries
 * `X-Twilio-Webhooks-Signature-Settings: key=<id>,algorithm=<HMAC_SHA1 or HMAC_SHA256>`, and is checked
 * with that algorithm under the setting `signingSecret`, when the id is the setting `signingKeyId`. That
 * the string is the same under such a key is to confirm. A header that names another key cannot be
 * proven now, since the setting may be out of date; a call with no such header while `signingKeyId` is
 * set is refused. No time is signed, so a call has no age rule: what stops a call recorded and posted
 * again is the sender's id the plugin names it by. Signatures are compared in constant time.
 */
final readonly class CallSignature
{
    /** The header that carries the signature. */
    public const string HEADER = 'X-Twilio-Signature';

    /** The header that names a signing key of the account's own. */
    public const string SETTINGS_HEADER = 'X-Twilio-Webhooks-Signature-Settings';

    /** The algorithms such a key signs with, by Twilio's name, as PHP names them. */
    public const array ALGORITHMS = ['HMAC_SHA1' => 'sha1', 'HMAC_SHA256' => 'sha256'];

    /**
     * The signature Twilio gives a call, as its header carries it.
     *
     * @param  string  $address  The address as it was given to Twilio, without its fragment.
     * @param  list<array{0: string, 1: string}>  $fields  The form's fields, as name and value.
     * @param  string  $secret  The secret it is signed under.
     * @param  string  $algorithm  The hash, as PHP names it: sha1 or sha256.
     */
    public static function of(string $address, #[\SensitiveParameter] array $fields, #[\SensitiveParameter] string $secret, string $algorithm = 'sha1'): string
    {
        usort($fields, static fn (array $one, array $other): int => strcmp($one[0], $other[0]) ?: strcmp($one[1], $other[1]));
        $signed = $address;
        foreach ($fields as [$name, $value]) {
            $signed .= $name.$value;
        }

        return base64_encode(hash_hmac($algorithm, $signed, $secret, true));
    }

    /**
     * Prove a call as it arrived.
     *
     * @param  IncomingWebhook  $call  The call, with its headers.
     * @param  TwilioCall  $form  Its body, read.
     * @param  TwilioSettings  $settings  The address, the secret and the key's id; complete for calls.
     * @return true|WebhookVerification|string True when it is Twilio's; a refused proof saying why; the id of the
     *                                         other signing key a call names, which cannot be proven now.
     */
    public static function check(IncomingWebhook $call, TwilioCall $form, TwilioSettings $settings): true|WebhookVerification|string
    {
        $signature = $call->header(self::HEADER);
        if ($signature === null || $signature === '') {
            return WebhookVerification::refused('The call carries no signature of Twilio\'s.');
        }
        $algorithm = 'sha1';
        $named = $call->header(self::SETTINGS_HEADER);
        if ($named === null && $settings->signingKeyId !== null) {
            return WebhookVerification::refused('The call is signed with the account\'s token, and the settings name a signing key of the account\'s own.');
        }
        if ($named !== null) {
            if (preg_match('/^key=([A-Za-z0-9_-]{1,100}),algorithm=([A-Z0-9_]{1,40})$/', trim($named), $parts) !== 1) {
                return WebhookVerification::refused('The call names its signing key in a form Twilio does not give.');
            }
            if ($parts[1] !== $settings->signingKeyId) {
                return $parts[1];
            }
            if (! isset(self::ALGORITHMS[$parts[2]])) {
                return WebhookVerification::refused('The call is signed with an algorithm the plugin does not know.');
            }
            $algorithm = self::ALGORITHMS[$parts[2]];
        }
        if (! hash_equals(self::of($settings->signedAddress(), $form->fields, (string) $settings->signingSecret, $algorithm), $signature)) {
            return WebhookVerification::refused('The call\'s signature does not verify under the signing secret in the settings.');
        }

        return true;
    }
}
