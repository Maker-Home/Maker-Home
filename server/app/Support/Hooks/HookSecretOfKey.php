<?php

declare(strict_types=1);

namespace App\Support\Hooks;

use App\Support\IntegrationKeys\KeyText;

/**
 * The signing secret of a piece of hardware's own subscription, worked out from its key (docs/design.md
 * HW-7, RFC 5869): HKDF with SHA-256 over the key's whole text as its bytes, with no salt and the label
 * {@see INFO}, 32 bytes written as 64 lowercase hexadecimal characters. Those characters are the HMAC key of
 * every delivery's signature, as a subscription's random secret is ({@see WebhookSignature}). The hardware
 * works out the same value from the key it holds, so nothing new is sent to it.
 */
final class HookSecretOfKey
{
    /** The label that binds the output to signing hooks, version 1. */
    public const string INFO = 'makerhome.hookSigning.v1';

    /** The bytes worked out. */
    private const int LENGTH = 32;

    /**
     * The secret of a key.
     *
     * @param  KeyText  $key  The key, whole.
     * @return string 64 lowercase hexadecimal characters.
     */
    public static function of(#[\SensitiveParameter] KeyText $key): string
    {
        return bin2hex(hash_hkdf('sha256', $key->text(), self::LENGTH, self::INFO));
    }
}
