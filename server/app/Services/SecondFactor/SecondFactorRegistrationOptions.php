<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use App\Support\SecondFactor\PasskeyOrigin;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Contracts\PasskeyUser;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Webauthn\AuthenticationExtensions\AuthenticationExtensions;
use Webauthn\AuthenticationExtensions\CredentialPropertiesInputExtension;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialRpEntity;

/**
 * The options a new passkey or security key is registered with (docs/design.md SEC-2, SEC-70, D117, D170,
 * R274): the library's own, but preferring, never requiring, a discoverable credential and user
 * verification, and asking the browser to say whether the credential it made is discoverable (the
 * `credProps` extension of WebAuthn). A passkey made discoverable and with the person verified signs them
 * in by itself; a plain security key with no room for a credential and no PIN still registers, as a
 * second factor alone, since a second factor always follows a first.
 *
 * The relying party is the address of the request in hand ({@see PasskeyOrigin}), and the keys left out
 * are the person's keys of that address, the only ones an authenticator could make again there.
 */
final class SecondFactorRegistrationOptions extends GenerateRegistrationOptions
{
    /**
     * @param  PasskeyOrigin  $address  The address the passkey is made for.
     */
    public function __construct(private readonly PasskeyOrigin $address) {}

    /**
     * The library's options, asking the browser to say whether the credential is discoverable.
     *
     * @param  Authenticatable  $user  The person, as the library sees the owner of a passkey.
     */
    #[\Override]
    public function __invoke(Authenticatable $user): PublicKeyCredentialCreationOptions
    {
        $options = parent::__invoke($user);
        $options->extensions = AuthenticationExtensions::create([CredentialPropertiesInputExtension::enable()]);

        return $options;
    }

    /**
     * Any authenticator, built in or carried, with a resident key and user verification preferred.
     */
    #[\Override]
    public function authenticatorSelection(): AuthenticatorSelectionCriteria
    {
        return AuthenticatorSelectionCriteria::create(
            authenticatorAttachment: AuthenticatorSelectionCriteria::AUTHENTICATOR_ATTACHMENT_NO_PREFERENCE,
            userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED,
            residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_PREFERRED,
        );
    }

    /**
     * The relying party of the request's address, named by its id as the library names it.
     */
    #[\Override]
    protected function relyingParty(): PublicKeyCredentialRpEntity
    {
        $id = $this->address->relyingPartyId();

        return PublicKeyCredentialRpEntity::create(name: $id, id: $id);
    }

    /**
     * The person's keys of the request's address, which an authenticator is not to register twice.
     *
     * @param  PasskeyUser  $user  The person, as the library sees the owner of a passkey.
     * @return array<PublicKeyCredentialDescriptor>
     */
    #[\Override]
    public function excludedCredentials(PasskeyUser $user): array
    {
        return $user->passkeys()->where('origin', $this->address->origin())->orderBy('id')->pluck('credential_id')->map(
            static fn (string $credentialId): PublicKeyCredentialDescriptor => PublicKeyCredentialDescriptor::create(
                PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
                Base64UrlSafe::decodeNoPadding($credentialId),
            ),
        )->all();
    }
}
