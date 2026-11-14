<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Passkeys;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * The challenge a person's passkey or security key answers as a second factor (docs/design.md SEC-2,
 * D117, D170): the library's own, allowing the person's keys, but preferring, never requiring, user
 * verification, so an answer without it is accepted, as {@see SecondFactorRegistrationOptions} has it.
 */
final class SecondFactorVerificationOptions extends GenerateVerificationOptions
{
    /**
     * A new challenge for the person's keys.
     *
     * @param  ?PasskeyUser  $user  The person, as the library sees the owner of a passkey.
     */
    #[\Override]
    public function __invoke(?PasskeyUser $user = null): PublicKeyCredentialRequestOptions
    {
        return PublicKeyCredentialRequestOptions::create(
            challenge: random_bytes(32),
            rpId: Passkeys::relyingPartyId(),
            allowCredentials: $this->allowCredentials($user),
            userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED,
            timeout: Passkeys::timeout(),
        );
    }
}
