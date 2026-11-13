<?php

declare(strict_types=1);

namespace App\Support\SecondFactor;

/**
 * An authenticator app about to be set up (docs/design.md SEC-2): the secret the app and the server will
 * share, and the address an app reads it from, which a page shows as a QR code. Nothing is stored until
 * the person types a code the app made from it; the page keeps the secret until then, and shows it to
 * the person and nobody else.
 */
final readonly class NewAuthenticator
{
    /**
     * @param  string  $secret  The shared secret, in base32 as an app takes it typed in.
     * @param  string  $setUpAddress  The `otpauth://` address an app reads the secret from.
     */
    public function __construct(
        #[\SensitiveParameter] public string $secret,
        #[\SensitiveParameter] public string $setUpAddress,
    ) {}
}
