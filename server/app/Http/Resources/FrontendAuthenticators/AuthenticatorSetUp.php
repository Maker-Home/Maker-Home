<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendAuthenticators;

use App\Support\Contract\Example;

/**
 * An authenticator app's set-up begun (SEC-2): the new secret, as text to type into the
 * app and as a QR code for it to scan, answered this once. It waits, in the browser's session at the
 * sign-in part and for that sign-in session alone, for the first code the app makes from it; nothing is
 * stored until then. A set-up begun again replaces this one.
 */
#[Example(['setUpId' => 'Vc9hM4pQ', 'secret' => 'JBSW Y3DP EHPK 3PXP', 'qrCode' => '<svg viewBox="0 0 29 29"><path d="M0 0h7v7H0z"/></svg>', 'expiresAt' => '2030-05-04T18:40:00Z'])]
final readonly class AuthenticatorSetUp
{
    /**
     * @param  string  $setUpId  The set-up's id, which confirming it names.
     * @param  string  $secret  The new secret in groups of four characters, to type into the app.
     * @param  string  $qrCode  The same secret as a QR code, an `<svg>` element with no script and no `style` attribute.
     * @param  \DateTimeInterface  $expiresAt  When the set-up stops waiting for its first code.
     */
    public function __construct(
        public string $setUpId,
        #[\SensitiveParameter] public string $secret,
        #[\SensitiveParameter] public string $qrCode,
        public \DateTimeInterface $expiresAt,
    ) {}
}
