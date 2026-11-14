<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use App\Support\SecondFactor\PasskeyAddress;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Passkeys;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * The challenge a person's passkey or security key answers as a second factor (docs/design.md SEC-2,
 * D117, D170, R274): the library's own, but preferring, never requiring, user verification, so an answer
 * without it is accepted, as {@see SecondFactorRegistrationOptions} has it.
 *
 * The relying party is the address of the request in hand ({@see PasskeyAddress}), and the keys allowed
 * are the person's keys of that address alone.
 */
final class SecondFactorVerificationOptions extends GenerateVerificationOptions
{
    /**
     * @param  PasskeyAddress  $address  The address the check is made for.
     */
    public function __construct(private readonly PasskeyAddress $address) {}

    /**
     * A new challenge for the person's keys of the request's address.
     *
     * @param  ?PasskeyUser  $user  The person, as the library sees the owner of a passkey.
     */
    #[\Override]
    public function __invoke(?PasskeyUser $user = null): PublicKeyCredentialRequestOptions
    {
        return PublicKeyCredentialRequestOptions::create(
            challenge: random_bytes(32),
            rpId: $this->address->relyingPartyId(),
            allowCredentials: $this->allowCredentials($user),
            userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED,
            timeout: Passkeys::timeout(),
        );
    }

    /**
     * The person's keys of the request's address; none without a person.
     *
     * @param  ?PasskeyUser  $user  The person, as the library sees the owner of a passkey.
     * @return array<PublicKeyCredentialDescriptor>
     */
    #[\Override]
    public function allowCredentials(?PasskeyUser $user): array
    {
        if ($user === null) {
            return [];
        }

        return $user->passkeys()->where('origin', $this->address->origin())->orderBy('id')->pluck('credential_id')->map(
            static fn (string $credentialId): PublicKeyCredentialDescriptor => PublicKeyCredentialDescriptor::create(
                PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
                Base64UrlSafe::decodeNoPadding($credentialId),
            ),
        )->all();
    }
}
