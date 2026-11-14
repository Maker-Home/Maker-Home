<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use App\Support\SecondFactor\PasskeyAddress;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Support\WebAuthn;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredentialCreationOptions;

/**
 * The passkeys library's check and store of a new passkey or security key, for the address of the
 * request in hand (docs/design.md SEC-2, R274): the answer is accepted only from that address's origin,
 * to options made for it, and the record names that origin as the address the passkey belongs to. The
 * address is {@see PasskeyAddress}'s at each call, never the library's shared configuration.
 */
final class StorePasskeyAtAddress extends StorePasskey
{
    /**
     * @param  PasskeyAddress  $address  The address the passkey is made for.
     */
    public function __construct(private readonly PasskeyAddress $address) {}

    /**
     * Check the authenticator's answer against the options, from the request's origin alone; options made
     * for another address register nothing here.
     *
     * @param  AuthenticatorAttestationResponse  $response  The authenticator's answer.
     * @param  PublicKeyCredentialCreationOptions  $options  The options this server gave.
     *
     * @throws InvalidPasskeyException For options made for another address.
     */
    #[\Override]
    protected function validate(AuthenticatorAttestationResponse $response, PublicKeyCredentialCreationOptions $options): CredentialRecord
    {
        if ($options->rp->id !== $this->address->relyingPartyId()) {
            throw InvalidPasskeyException::make('Unable to register passkey. Please try again.');
        }

        return $this->address->attestationValidator()->check(
            authenticatorAttestationResponse: $response,
            publicKeyCredentialCreationOptions: $options,
            host: $this->address->relyingPartyId(),
        );
    }

    /**
     * Store the passkey for its owner, naming the address it was made at.
     *
     * @param  PasskeyUser  $user  The person, as the library sees the owner of a passkey.
     * @param  string  $name  What they call it.
     * @param  CredentialRecord  $source  The credential the check gave.
     */
    #[\Override]
    public function createPasskey(PasskeyUser $user, string $name, CredentialRecord $source): Passkey
    {
        return $user->passkeys()->create([
            'name' => $name,
            'credential_id' => Base64UrlSafe::encodeUnpadded($source->publicKeyCredentialId),
            'credential' => json_decode(WebAuthn::toJson($source), true, flags: JSON_THROW_ON_ERROR),
            'origin' => $this->address->origin(),
        ]);
    }
}
