<?php

declare(strict_types=1);

namespace App\Support\Hooks;

/**
 * The signature of a delivery to an outgoing webhook (docs/design.md INT-8, and the contract's
 * `webhooks.hookDelivery`): the lowercase hexadecimal HMAC-SHA-256, keyed with the subscription's signing
 * secret, of the `MH-Timestamp` value, a full stop, and the body exactly as sent. The time is inside what
 * is signed, so a receiver that refuses an old time refuses a replayed copy too.
 */
final class WebhookSignature
{
    /** The header that carries when the delivery was signed. */
    public const string TIMESTAMP_HEADER = 'MH-Timestamp';

    /** The header that carries the signature. */
    public const string SIGNATURE_HEADER = 'MH-Signature';

    /** How the time is written: UTC, ISO 8601, to the second. */
    public const string TIMESTAMP_FORMAT = 'Y-m-d\TH:i:s\Z';

    /**
     * The signature of one delivery.
     *
     * @param  string  $secret  The subscription's signing secret.
     * @param  string  $timestamp  The `MH-Timestamp` value.
     * @param  string  $body  The body, exactly as sent.
     * @return string 64 lowercase hexadecimal characters.
     */
    public static function sign(#[\SensitiveParameter] string $secret, string $timestamp, string $body): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /**
     * Whether a signature is the one a secret makes, compared in constant time: what a receiver checks.
     *
     * @param  string  $secret  The signing secret.
     * @param  string  $timestamp  The `MH-Timestamp` value received.
     * @param  string  $body  The body received.
     * @param  string  $signature  The `MH-Signature` value received.
     */
    public static function verify(#[\SensitiveParameter] string $secret, string $timestamp, string $body, string $signature): bool
    {
        return hash_equals(self::sign($secret, $timestamp, $body), $signature);
    }
}
