<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Enums\AddressVoucher;
use App\Enums\CallerType;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Support\PublicId;
use Illuminate\Http\Request;

/**
 * Who is calling one request (docs/design.md section 5.3, API-17, API-24): what the API layer's first
 * step after routing found, kept on the request for every later step.
 *
 * A token is named by the sign-in session it belongs to and carries its scopes: a person's from signing
 * in, a personal one, a hand-over's, or a single-purpose link's (API-19, API-20). Every token names its
 * person but a link's that went to an address belonging to no person on record, which names its session
 * and no person (R56). A key comes alone, or beside a person's token when a frontend calls for a person.
 * Nobody is a call that sent no credential. Every id is a public id.
 */
final readonly class Caller
{
    /** The request attribute it is kept under. */
    private const string ATTRIBUTE = 'mh.caller';

    /**
     * @param  CredentialType  $credential  The token's type, a key alone, or none.
     * @param  ?PublicId  $personId  The person, when a token came; none for a link's token that stands
     *                               for an address.
     * @param  ?PublicId  $signInSessionId  The sign-in session the token belongs to, when a token came.
     * @param  list<TokenScope>  $scopes  The token's scopes; none without a token.
     * @param  ?PublicId  $integrationKeyId  The key, when one came, alone or beside a token.
     * @param  ?IntegrationKeyType  $keyType  The type of a key that came alone, as the step that identifies the
     *                                        caller read it with the key; null where none was read, which
     *                                        {@see self::type()} takes as a frontend's key.
     *
     * @throws \InvalidArgumentException When the facts do not fit together.
     */
    public function __construct(
        public CredentialType $credential,
        public ?PublicId $personId = null,
        public ?PublicId $signInSessionId = null,
        public array $scopes = [],
        public ?PublicId $integrationKeyId = null,
        public ?IntegrationKeyType $keyType = null,
    ) {
        $isToken = in_array($credential, [CredentialType::Token, CredentialType::PersonalToken, CredentialType::Link, CredentialType::HandOver], true);
        if ($isToken !== ($signInSessionId !== null) || ($personId !== null && ! $isToken)) {
            throw new \InvalidArgumentException('A token names its sign-in session, and only a token names a session or a person.');
        }
        if ($isToken && $personId === null && $credential !== CredentialType::Link) {
            throw new \InvalidArgumentException('Only a link\'s token may name no person (R56).');
        }
        if ($isToken !== ($scopes !== [])) {
            throw new \InvalidArgumentException('A token carries its scopes, and only a token does.');
        }
        if ($credential === CredentialType::IntegrationKey && $integrationKeyId === null) {
            throw new \InvalidArgumentException('A key alone names the key.');
        }
        if ($credential === CredentialType::None && $integrationKeyId !== null) {
            throw new \InvalidArgumentException('A call with no credential names no key.');
        }
        if ($credential === CredentialType::CommandLine) {
            throw new \InvalidArgumentException('The command line does not call the API.');
        }
    }

    /**
     * A call that sent no credential.
     */
    public static function nobody(): self
    {
        return new self(CredentialType::None);
    }

    /**
     * The caller the identifying step kept on a request.
     *
     * @param  Request  $request  A request that has passed that step.
     *
     * @throws \LogicException When the step has not run: a step is out of order.
     */
    public static function of(Request $request): self
    {
        $caller = $request->attributes->get(self::ATTRIBUTE);
        if (! $caller instanceof self) {
            throw new \LogicException('The caller is asked for before the API layer identified it.');
        }

        return $caller;
    }

    /**
     * The caller the identifying step kept on a request; null on a request that step never ran for, as
     * one of the server's own pages.
     *
     * @param  Request  $request  The request.
     */
    public static function find(Request $request): ?self
    {
        $caller = $request->attributes->get(self::ATTRIBUTE);

        return $caller instanceof self ? $caller : null;
    }

    /**
     * Keep this caller on a request, for the steps after.
     *
     * @param  Request  $request  The request.
     */
    public function keepOn(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, $this);
    }

    /**
     * Who the caller is, as an answer is written for it (docs/design.md SEC-10): a person signed in whose token
     * reaches beyond one record, a general key alone, a frontend's key alone, which calls for a visitor, or
     * nobody. A key alone whose type was not read with it is taken as a frontend's, which is given least.
     */
    public function type(): CallerType
    {
        if ($this->signedInPersonId() !== null) {
            return array_filter($this->scopes, static fn (TokenScope $scope): bool => ! $scope->issuedForOneRecord()) !== []
                ? CallerType::Person
                : CallerType::Nobody;
        }
        if ($this->credential === CredentialType::IntegrationKey) {
            return $this->keyType === IntegrationKeyType::General ? CallerType::Key : CallerType::Visitor;
        }

        return CallerType::Nobody;
    }

    /**
     * Whether no credential came.
     */
    public function isNobody(): bool
    {
        return $this->credential === CredentialType::None;
    }

    /**
     * Whether a token came, alone or beside a key: a person's, or a link's that names no person.
     */
    public function hasToken(): bool
    {
        return $this->signInSessionId !== null;
    }

    /**
     * The person signed in: the person of a token of everything they may do or of a personal token; null
     * for a call with no token, a key alone, and a token issued for one record, a single-purpose link's or
     * a hand-over's, which never signs its person in to anything else (SEC-32, SEC-33, API-24). A public
     * operation that acts for whoever is signed in asks this, never for the person a token names.
     */
    public function signedInPersonId(): ?PublicId
    {
        return in_array($this->credential, [CredentialType::Token, CredentialType::PersonalToken], true) ? $this->personId : null;
    }

    /**
     * Whether the caller is somebody, whom a check that the caller is a person is never asked of (docs/design.md
     * SEC-12, SEC-15, API-18, API-22): a person signed in, by a token of everything they may do or a personal
     * token, alone or beside a key, or an integration key that calls for itself. Nobody is a call with no
     * credential, a single-purpose link's or a hand-over's token, which signs nobody in, and a key that states
     * the address of the visitor it calls for (a frontend's key, {@see AddressVoucher::FrontendKey}), which
     * stands for that visitor.
     *
     * @param  AddressDetails  $details  Where the call came from, and who vouched for its address.
     */
    public function isSomebody(AddressDetails $details): bool
    {
        if ($this->signedInPersonId() !== null) {
            return true;
        }

        return $this->credential === CredentialType::IntegrationKey && $this->integrationKeyId !== null && $details->vouchedBy !== AddressVoucher::FrontendKey;
    }

    /**
     * The caller as the log names it: the person, or the link's session that stands for an address, or the
     * key alone, or nobody.
     */
    public function logName(): string
    {
        return match (true) {
            $this->personId !== null => 'person:'.$this->personId->value,
            $this->signInSessionId !== null => 'link:'.$this->signInSessionId->value,
            $this->integrationKeyId !== null => 'integrationKey:'.$this->integrationKeyId->value,
            default => 'nobody',
        };
    }
}
