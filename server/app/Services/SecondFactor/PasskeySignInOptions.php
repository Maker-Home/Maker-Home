<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use App\Support\SecondFactor\PasskeyOrigin;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Passkeys;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * The challenge a passkey answers to sign a person in by itself (docs/design.md SEC-70, SEC-2, D170):
 * nobody is named before it is answered, so it allows every credential, and the browser offers the
 * discoverable passkeys it holds for the site; and it requires user verification, so the authenticator
 * verified the person before it answered, and the passkey stands for both factors.
 *
 * The relying party is the address of the request in hand ({@see PasskeyOrigin}), as a second factor's
 * challenge has it.
 */
final class PasskeySignInOptions extends GenerateVerificationOptions
{
    /**
     * @param  PasskeyOrigin  $address  The address the sign-in is made at.
     */
    public function __construct(private readonly PasskeyOrigin $address) {}

    /**
     * A new challenge for any discoverable passkey of the request's address.
     *
     * @param  ?PasskeyUser  $user  Nobody: the passkey names its person when it answers.
     */
    #[\Override]
    public function __invoke(?PasskeyUser $user = null): PublicKeyCredentialRequestOptions
    {
        return PublicKeyCredentialRequestOptions::create(
            challenge: random_bytes(32),
            rpId: $this->address->relyingPartyId(),
            allowCredentials: [],
            userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            timeout: Passkeys::timeout(),
        );
    }

    /**
     * None: the browser offers the discoverable passkeys it holds.
     *
     * @param  ?PasskeyUser  $user  Nobody.
     * @return array<PublicKeyCredentialDescriptor>
     */
    #[\Override]
    public function allowCredentials(?PasskeyUser $user): array
    {
        return [];
    }
}
