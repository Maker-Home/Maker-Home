<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Webauthn\AuthenticatorSelectionCriteria;

/**
 * The options a new passkey or security key is registered with as a second factor (docs/design.md SEC-2,
 * D117, D170): the library's own, but asking for no discoverable credential and preferring, never
 * requiring, user verification. Here a key always follows a first factor, so having it is the second
 * factor, and a plain security key with no room for a credential and no PIN can be registered too.
 */
final class SecondFactorRegistrationOptions extends GenerateRegistrationOptions
{
    /**
     * Any authenticator, built in or carried, with a resident key discouraged and user verification
     * preferred.
     */
    #[\Override]
    public function authenticatorSelection(): AuthenticatorSelectionCriteria
    {
        return AuthenticatorSelectionCriteria::create(
            authenticatorAttachment: AuthenticatorSelectionCriteria::AUTHENTICATOR_ATTACHMENT_NO_PREFERENCE,
            userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED,
            residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_DISCOURAGED,
        );
    }
}
