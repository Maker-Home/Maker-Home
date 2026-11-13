<?php

declare(strict_types=1);

namespace App\Support\SecondFactor;

use App\Support\Secrets\KeyPurpose;

/**
 * The purposes of the keys the second factor part derives from the master key (docs/design.md SEC-64):
 * one that encrypts the authenticator apps' secrets, and one that makes each person's passkey handle.
 */
final class SecondFactorKeys
{
    /**
     * The purpose an authenticator app's secret is encrypted for.
     */
    public static function authenticatorSecrets(): KeyPurpose
    {
        return new KeyPurpose('authenticatorSecrets', 1);
    }

    /**
     * The purpose of the key a person's passkey handle is made with.
     */
    public static function passkeyHandles(): KeyPurpose
    {
        return new KeyPurpose('passkeyHandles', 1);
    }
}
