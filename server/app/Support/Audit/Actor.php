<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\AddressVoucher;
use App\Enums\CredentialType;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\RequestIds;

/**
 * Who acted, and how, as every audit entry records it (docs/design.md AUD-1, AUD-4, AUD-5, OPS-31, LOG-2).
 *
 * The details: where the work started (`origin`); who did it (`type`, with the person or the integration
 * key); the person it was done for (`forPersonId`: the person a command-line write is made for, the
 * person who scheduled a job, or the person who typed in a hand-over); what caused something the system
 * did by itself (`cause`); the credential and its scope; the operation; the request id; and where the
 * request came from, which is three facts (the address stated, the connection's own address, and what
 * vouched for the first, with the frontend key that did). A command-line actor also names the host and
 * the operating-system account. A person acting with a token names the sign-in session it belongs to, or
 * the personal token (its own session), so one token's writes can be told from another's (API-18). A
 * single-purpose link that stands for an address and no person acts as the link, named by the sign-in
 * session its token belongs to, which names the link, and no person (R56). Beside them, and not in the
 * trail, the first-party frontend the call came through, its key and the origin it stated, which a job
 * pushed in the call carries on, so a link the work causes lands there (API-13).
 *
 * The constructor refuses a combination the trail could not answer for, by throwing: setting an actor
 * is wiring, so a wrong one is a bug, not an answer. Every id is a public id; no row key is ever here.
 */
final readonly class Actor
{
    /**
     * @param  ActorOrigin  $origin  Where the work started.
     * @param  ActorType  $type  Who did it.
     * @param  CredentialType  $credentialType  Through which credential.
     * @param  ?string  $requestId  The request id (LOG-2, {@see RequestIds}); required for a request.
     * @param  ?string  $personId  The person acting; required for a person.
     * @param  ?string  $integrationKeyId  The integration key acting; required for a key.
     * @param  ?string  $forPersonId  The person the work was done for; required for the command line.
     * @param  ?string  $cause  What caused it; required for the system.
     * @param  ?string  $scope  The credential's scope, as the scope catalogue names it.
     * @param  ?string  $operationId  The operation used.
     * @param  ?string  $statedAddress  The address stated for the caller.
     * @param  ?string  $connectionAddress  The connection's own address; required for a request.
     * @param  AddressVoucher  $addressVouchedBy  What vouched for the stated address.
     * @param  ?string  $vouchingIntegrationKeyId  The frontend key that vouched, when one did.
     * @param  ?string  $host  The host a command ran on; required for the command line.
     * @param  ?string  $systemAccount  The operating-system account it ran as; required for the command line.
     * @param  ?string  $signInSessionId  The sign-in session or personal token a person's token belongs to;
     *                                    required for a link, whose token's session names it.
     * @param  ?string  $frontendKeyId  The key of the first-party frontend the call came through, or that
     *                                  the request a job was pushed in came through: a frontend's key
     *                                  that may state the caller's address, whether or not it stated one.
     * @param  ?string  $frontendOrigin  The origin that frontend stated for itself, checked against the
     *                                   client its live marked key names; null where none passed.
     *
     * @throws \InvalidArgumentException When the facts do not fit together.
     */
    public function __construct(
        public ActorOrigin $origin,
        public ActorType $type,
        public CredentialType $credentialType,
        public ?string $requestId,
        public ?string $personId = null,
        public ?string $integrationKeyId = null,
        public ?string $forPersonId = null,
        public ?string $cause = null,
        public ?string $scope = null,
        public ?string $operationId = null,
        public ?string $statedAddress = null,
        public ?string $connectionAddress = null,
        public AddressVoucher $addressVouchedBy = AddressVoucher::None,
        public ?string $vouchingIntegrationKeyId = null,
        public ?string $host = null,
        public ?string $systemAccount = null,
        public ?string $signInSessionId = null,
        public ?string $frontendKeyId = null,
        public ?string $frontendOrigin = null,
    ) {
        if ($requestId !== null && ! RequestIds::isWellFormed($requestId)) {
            throw new \InvalidArgumentException("An actor's requestId has the shape of a request id.");
        }
        foreach (['personId' => $personId, 'integrationKeyId' => $integrationKeyId,
            'forPersonId' => $forPersonId, 'vouchingIntegrationKeyId' => $vouchingIntegrationKeyId, 'signInSessionId' => $signInSessionId,
            'frontendKeyId' => $frontendKeyId] as $name => $id) {
            if ($id !== null && PublicId::fromText($id) instanceof Refusal) {
                throw new \InvalidArgumentException("An actor's {$name} is a public id.");
            }
        }
        $this->requireFor($type === ActorType::Person, $personId, 'A person acting names the person.');
        $this->requireFor($type === ActorType::IntegrationKey, $integrationKeyId, 'An integration key acting names the key.');
        $this->requireFor($type === ActorType::System, $cause, 'The system acting by itself names what caused it (AUD-4).');
        if (($origin === ActorOrigin::CommandLine) !== ($type === ActorType::CommandLine)) {
            throw new \InvalidArgumentException('The command line is both the origin and the actor, or neither.');
        }
        if ($type === ActorType::CommandLine) {
            $this->requireFor(true, $forPersonId, 'A write from the command line names the person it is made for (OPS-31).');
            $this->requireFor(true, $host, 'A write from the command line names the host.');
            $this->requireFor(true, $systemAccount, 'A write from the command line names the operating-system account.');
            if ($credentialType !== CredentialType::CommandLine) {
                throw new \InvalidArgumentException('The command line acts through the command line credential.');
            }
        }
        if ($origin === ActorOrigin::Request) {
            $this->requireFor(true, $requestId, 'A request has a request id (LOG-2).');
            $this->requireFor(true, $connectionAddress, 'A request has the address of its connection.');
            if ($type === ActorType::System && $credentialType !== CredentialType::None) {
                throw new \InvalidArgumentException('A request that no person or key made came with no credential.');
            }
        }
        if ($signInSessionId !== null && $type !== ActorType::Person && $type !== ActorType::Link) {
            throw new \InvalidArgumentException('Only a person or a link acting with a token names a sign-in session.');
        }
        if ($type === ActorType::Link) {
            $this->requireFor(true, $signInSessionId, 'A link acting names the sign-in session its token belongs to (R56).');
            if ($credentialType !== CredentialType::Link || $personId !== null) {
                throw new \InvalidArgumentException('A link acts through its own token and for no person (R56).');
            }
        }
        if (($origin === ActorOrigin::Job || $origin === ActorOrigin::Import) && $type !== ActorType::System) {
            throw new \InvalidArgumentException('A job or an import is the system acting (AUD-4).');
        }
        if (($statedAddress !== null) === ($addressVouchedBy === AddressVoucher::None)) {
            throw new \InvalidArgumentException('A stated address is believed only with what vouched for it, and only then (SEC-54).');
        }
        if (($addressVouchedBy === AddressVoucher::FrontendKey) !== ($vouchingIntegrationKeyId !== null)) {
            throw new \InvalidArgumentException("A frontend's key that vouched is named, and only then.");
        }
        if ($frontendOrigin !== null && $frontendKeyId === null) {
            throw new \InvalidArgumentException("A frontend's origin is kept only with the key it came through.");
        }
    }

    /**
     * Throw when a fact the actor needs is missing.
     *
     * @param  bool  $needed  Whether the fact is needed.
     * @param  ?string  $value  The fact.
     * @param  string  $reason  What is missing, for the developer.
     *
     * @throws \InvalidArgumentException When it is needed and missing.
     */
    private function requireFor(bool $needed, ?string $value, string $reason): void
    {
        if ($needed && ($value === null || $value === '')) {
            throw new \InvalidArgumentException($reason);
        }
    }
}
