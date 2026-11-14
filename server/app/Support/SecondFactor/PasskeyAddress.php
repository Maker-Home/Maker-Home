<?php

declare(strict_types=1);

namespace App\Support\SecondFactor;

use App\Support\FirstParty\FrontendOrigin;
use Illuminate\Http\Request;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;

/**
 * The address a passkey ceremony is made for, read from the request in hand at each call (docs/design.md
 * SEC-2, R274, API-17): the first-party frontend's address where the first-party step kept one on the
 * request, under {@see FIRST_PARTY_ORIGIN}, and otherwise the server's own. A passkey belongs to the
 * address it was made at, and a check offers and accepts only the passkeys of the address it is made at.
 *
 * The address is an origin in canonical form, as {@see FrontendOrigin} alone decides it: the scheme and
 * the host in lower case, a default port left out, no path. Its host is the relying party's id. The options a ceremony hands the
 * browser and the library's validators of an answer are built from it each time, and never from the
 * passkeys library's shared configuration, which holds no address at all: a process that serves one
 * request for a frontend and the next for the server's pages, a test run or a worker, checks each for
 * its own address.
 */
final readonly class PasskeyAddress
{
    /** The request attribute the first-party step keeps the frontend's address under, as an origin. */
    public const string FIRST_PARTY_ORIGIN = 'mh.firstPartyOrigin';

    /**
     * @param  \Closure(): Request  $request  The request in hand, asked at each call.
     * @param  \Closure(): string  $serverAddress  The server's own address, asked at each call.
     */
    public function __construct(
        private \Closure $request,
        private \Closure $serverAddress,
    ) {}

    /**
     * The origin of the request's ceremony: the first-party frontend's, or the server's own.
     *
     * @throws \LogicException Where what is kept under the attribute, or the server's own address, is
     *                         not an origin: the step keeps only an origin it accepted.
     */
    public function origin(): string
    {
        $kept = ($this->request)()->attributes->get(self::FIRST_PARTY_ORIGIN);
        if ($kept !== null) {
            $origin = is_string($kept) ? FrontendOrigin::ofStated($kept)?->text() : null;

            return $origin ?? throw new \LogicException('The first-party step keeps the frontend\'s address as an origin.');
        }

        return $this->serverOrigin();
    }

    /**
     * The server's own origin, where a passkey made on its own pages belongs.
     *
     * @throws \LogicException Where the server's configured address is not an origin.
     */
    public function serverOrigin(): string
    {
        return FrontendOrigin::ofAddress(($this->serverAddress)())?->text() ?? throw new \LogicException('The server\'s address is an origin.');
    }

    /**
     * The relying party's id for the request's ceremony: the host of its origin.
     */
    public function relyingPartyId(): string
    {
        return (string) parse_url($this->origin(), PHP_URL_HOST);
    }

    /**
     * The library's validator of a new passkey's answer, which accepts the request's origin alone.
     */
    public function attestationValidator(): AuthenticatorAttestationResponseValidator
    {
        return AuthenticatorAttestationResponseValidator::create(ceremonyStepManager: $this->steps()->creationCeremony());
    }

    /**
     * The library's validator of a passkey's answer to a challenge, which accepts the request's origin alone.
     */
    public function assertionValidator(): AuthenticatorAssertionResponseValidator
    {
        return AuthenticatorAssertionResponseValidator::create(ceremonyStepManager: $this->steps()->requestCeremony());
    }

    /**
     * The steps of a ceremony, as the library sets them up, with the request's origin as the one allowed
     * and only the attestation that states nothing accepted, as the library has it.
     */
    private function steps(): CeremonyStepManagerFactory
    {
        $attestations = AttestationStatementSupportManager::create();
        $attestations->add(NoneAttestationStatementSupport::create());
        $factory = new CeremonyStepManagerFactory;
        $factory->setAllowedOrigins([$this->origin()]);
        $factory->setAttestationStatementSupportManager($attestations);

        return $factory;
    }
}
