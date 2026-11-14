<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use App\Models\SecondFactor\Passkey as AddressedPasskey;
use App\Support\SecondFactor\PasskeyAddress;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Support\WebAuthn;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * The passkeys library's check of a passkey's answer to a challenge, for the address of the request in
 * hand (docs/design.md SEC-2, R274): only a passkey that belongs to that address answers, and only from
 * that address's origin, to a challenge made for it. A passkey of another address is refused as one not
 * recognized, before its signature is read. The address is {@see PasskeyAddress}'s at each call, never
 * the library's shared configuration.
 */
final class VerifyPasskeyAtAddress extends VerifyPasskey
{
    /**
     * @param  PasskeyAddress  $address  The address the check is made for.
     */
    public function __construct(private readonly PasskeyAddress $address) {}

    /**
     * Refuse a passkey that is not the person's, or that belongs to another address.
     *
     * @param  Passkey  $passkey  The passkey the answer names.
     * @param  ?PasskeyUser  $user  The person, as the library sees the owner of a passkey.
     *
     * @throws InvalidPasskeyException For a passkey of another person or of another address.
     */
    #[\Override]
    public function ensurePasskeyBelongsToUser(Passkey $passkey, ?PasskeyUser $user): void
    {
        parent::ensurePasskeyBelongsToUser($passkey, $user);
        if (! $passkey instanceof AddressedPasskey || $passkey->origin !== $this->address->origin()) {
            throw InvalidPasskeyException::make('Passkey not recognized. It may have been removed from your account.');
        }
    }

    /**
     * Check the answer against the stored credential and the challenge, from the request's origin alone;
     * a challenge made for another address is answered nowhere else.
     *
     * @param  AuthenticatorAssertionResponse  $response  The authenticator's answer.
     * @param  Passkey  $passkey  The passkey it names.
     * @param  PublicKeyCredentialRequestOptions  $options  The challenge this server made.
     *
     * @throws InvalidPasskeyException For a challenge made for another address.
     */
    #[\Override]
    protected function validate(AuthenticatorAssertionResponse $response, Passkey $passkey, PublicKeyCredentialRequestOptions $options): CredentialRecord
    {
        if ($options->rpId !== $this->address->relyingPartyId()) {
            throw InvalidPasskeyException::make('Unable to verify passkey. Please try again.');
        }
        $source = WebAuthn::fromJson(json_encode($passkey->credential, JSON_THROW_ON_ERROR), CredentialRecord::class);

        return $this->address->assertionValidator()->check(
            credentialRecord: $source,
            authenticatorAssertionResponse: $response,
            publicKeyCredentialRequestOptions: $options,
            host: $this->address->relyingPartyId(),
            userHandle: $source->userHandle,
        );
    }
}
