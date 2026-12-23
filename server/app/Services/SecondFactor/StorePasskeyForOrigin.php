<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use App\Support\SecondFactor\PasskeyOrigin;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Support\WebAuthn;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;

/**
 * The passkeys library's check and store of a new passkey or security key, for the address of the
 * request in hand (SEC-2): the answer is accepted only from that address's origin, to options made for
 * it, and the record names that origin as the address the passkey belongs to. The address is
 * {@see PasskeyOrigin}'s at each call, never the library's shared configuration. The record also says
 * how the passkey was registered (SEC-70): whether the authenticator verified the person, which the
 * library's check of the answer reads from its flags, and whether the credential is discoverable, as the
 * browser said in its answer.
 */
final class StorePasskeyForOrigin extends StorePasskey
{
    /**
     * @param  PasskeyOrigin  $address  The address the passkey is made for.
     */
    public function __construct(private readonly PasskeyOrigin $address) {}

    /**
     * Check and store a new passkey, as the library's own action does, recording whether the browser said
     * its credential is discoverable.
     *
     * @param  string  $name  What the person calls it.
     * @param  ?bool  $discoverable  Whether the browser said the credential is discoverable; null where it did not say.
     *
     * @throws InvalidPasskeyException For an answer that does not verify, or a credential registered already.
     */
    public function store(PasskeyUser $user, string $name, PublicKeyCredential $credential, PublicKeyCredentialCreationOptions $options, ?bool $discoverable): Passkey
    {
        $source = $this->validate($this->getResponse($credential), $options);
        $this->ensureCredentialIsUnique($source);
        $passkey = $this->createWith($user, $name, $source, $discoverable);
        PasskeyRegistered::dispatch($user, $passkey);

        return $passkey;
    }

    /**
     * Check the authenticator's answer against the options, from the request's origin alone; options made
     * for another address register nothing here.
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
        return $this->createWith($user, $name, $source, null);
    }

    /**
     * Store the passkey for its owner, naming the address it was made at and how it was registered.
     *
     * @param  CredentialRecord  $source  The credential the check gave, whose flag of user verification is the registration's.
     * @param  ?bool  $discoverable  Whether the browser said the credential is discoverable; null where it did not say.
     */
    private function createWith(PasskeyUser $user, string $name, CredentialRecord $source, ?bool $discoverable): Passkey
    {
        return $user->passkeys()->create([
            'name' => $name,
            'credential_id' => Base64UrlSafe::encodeUnpadded($source->publicKeyCredentialId),
            'credential' => json_decode(WebAuthn::toJson($source), true, flags: JSON_THROW_ON_ERROR),
            'origin' => $this->address->origin(),
            'registered_with_user_verification' => $source->uvInitialized === true,
            'discoverable' => $discoverable,
        ]);
    }
}
