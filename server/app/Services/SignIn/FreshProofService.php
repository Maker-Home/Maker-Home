<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\FreshProofVerifier;
use App\Contracts\People\SecondFactorStates;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\FreshProofs;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\FreshProof as FreshProofAsked;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CredentialKind;
use App\Enums\SignIn\SignInFactor;
use App\Enums\WorkingTable;
use App\Models\SignIn\Client;
use App\Models\SignIn\FreshProof;
use App\Models\SignIn\SignInSession;
use App\Services\Audit\WorkingStore;
use App\Services\SignInPages\ProofGiving;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\SignIn\CurrentAccessToken;
use App\Support\SignIn\PendingProofUses;
use App\Support\SignIn\SignInPageAddresses;
use App\Support\SignIn\SignInSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Psr\Clock\ClockInterface;

/**
 * Fresh proofs (docs/design.md SEC-59, API-13, API-14, API-24): the one place a proof is asked for,
 * given and counted.
 *
 * A proof is recorded on the sign-in session of the token the call is made with. It counts only for a
 * browser's token whose scope can give one; a personal token never has one. One asked for an operation
 * that asks for a recent proof, and given within the setting's seconds, is a recent proof for every such
 * operation. One asked for an operation that asks each time counts for one call of that operation on
 * exactly the records it was asked for, once, within its own shorter setting, and never as a recent
 * proof: the API layer's step names it here, and the call claims it as the first statement of its own
 * transaction ({@see claim()}), so a call
 * refused or failed afterwards rolls the claim back and leaves the proof unused. Of two calls racing for
 * one proof, the second waits on the first one's claim, finds it taken once that commits, and is refused
 * before its code runs.
 *
 * A proof is given only by the browser signed in to the proof's own session, while it still waits, and
 * only with a factor that person may prove with: a second factor where they have one set up, and
 * otherwise their password or a new emailed link (SEC-59). One asked with a return address is given on
 * the server's proof pages; one asked with none, by a first-party frontend for its own dialog, is given
 * only through that frontend's operations ({@see ProofGiving}).
 */
final readonly class FreshProofService implements FreshProofs, FreshProofVerifier
{
    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  ClockInterface  $clock  The time now.
     * @param  SettingsReader  $settings  How long a proof counts and waits.
     * @param  SignInSessions  $sessions  Whether the proof's session is live.
     * @param  WorkingStore  $working  The claims that a proof was used.
     * @param  PendingProofUses  $pending  The proofs the current call will use.
     * @param  Router  $router  The operations, to find the one a proof is asked for.
     * @param  OperationDeclarations  $operations  What each operation declares.
     * @param  SignInPageAddresses  $pages  Where a proof is given.
     * @param  SecondFactorStates  $secondFactors  Whether a person proves with a second factor.
     */
    public function __construct(
        private ConnectionInterface $database,
        private ClockInterface $clock,
        private SettingsReader $settings,
        private SignInSessions $sessions,
        private WorkingStore $working,
        private PendingProofUses $pending,
        private Router $router,
        private OperationDeclarations $operations,
        private SignInPageAddresses $pages,
        private SecondFactorStates $secondFactors,
    ) {}

    /**
     * Whether a proof that counts is there for this call; one for `each` is named to be used.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  FreshProofAsked  $asked  `each` or `recent`.
     * @param  string  $operationId  The operation.
     * @param  list<string>  $recordIds  The ids in its path, in order.
     */
    #[\Override]
    public function hasProof(Caller $caller, FreshProofAsked $asked, string $operationId, array $recordIds): bool
    {
        if ($caller->credential !== CredentialKind::Token || $caller->signInSessionId === null) {
            return false;
        }
        foreach ($caller->scopes as $scope) {
            if (! $scope->canGiveFreshProof()) {
                return false;
            }
        }
        $session = $this->sessions->live($caller->signInSessionId->value);
        if ($session === null) {
            return false;
        }
        $within = $asked === FreshProofAsked::Recent ? SignInSettings::FRESH_PROOF_SECONDS : SignInSettings::ONE_CALL_PROOF_SECONDS;
        $given = FreshProof::query()->where('sign_in_session_id', $session->id)->whereNotNull('given_at')
            ->where('given_at', '>=', $this->now()->subSeconds($this->settings->integer($within))->format(SignInSessionService::MOMENT_FORMAT));
        if ($asked === FreshProofAsked::Recent) {
            return $given->whereIn('operation', $this->operationsAsking(FreshProofAsked::Recent))->exists();
        }
        $candidates = $given->where('operation', $operationId)
            ->whereNotExists(static fn (Builder $used): Builder => $used->from(WorkingTable::FreshProofUses->value)->whereColumn('fresh_proof_uses.fresh_proof_id', 'fresh_proofs.id'))
            ->orderBy('given_at')->get();
        foreach ($candidates as $proof) {
            if ($proof->record_ids === $recordIds) {
                $this->pending->add($proof->id);

                return true;
            }
        }

        return false;
    }

    /**
     * Claim every proof the call named as used, as the first statement of its transaction. A claim
     * another call holds is waited on: the database holds the second insert of a key until the first
     * transaction ends.
     */
    #[\Override]
    public function claim(): bool
    {
        $proofIds = $this->pending->take();
        if ($proofIds === []) {
            return true;
        }
        $now = $this->now()->format(SignInSessionService::MOMENT_FORMAT);
        $rows = array_map(static fn (int $proofId): array => ['fresh_proof_id' => $proofId, 'used_at' => $now], $proofIds);

        return $this->working->write(WorkingTable::FreshProofUses, static fn (Builder $uses): int => $uses->insertOrIgnore($rows)) === count($rows);
    }

    /**
     * Forget the proofs named, when the call ends without reaching its transaction.
     */
    public function forgetPending(): void
    {
        $this->pending->take();
    }

    /**
     * Ask for a proof.
     *
     * @param  CurrentAccessToken  $token  The token the call is made with.
     * @param  string  $operationId  The operation.
     * @param  array<string, string>  $pathParameters  Its path parameters, by name.
     * @param  ?string  $returnAddress  Where to send the browser back; null for a first-party frontend's own dialog.
     * @param  ?string  $state  The client's value; null exactly when the address is.
     *
     * @throws \LogicException For a state with no address, or an address with no state.
     */
    #[\Override]
    public function request(CurrentAccessToken $token, string $operationId, array $pathParameters, ?string $returnAddress = null, ?string $state = null): FreshProof|Refusal
    {
        if (($returnAddress === null) !== ($state === null)) {
            throw new \LogicException('A proof is asked with a return address and a state, or with neither.');
        }
        $route = $this->routeOf($operationId);
        if ($route === null || $this->operations->read($route)->freshProof === FreshProofAsked::None) {
            return new Refusal(
                RefusalCode::NoProofAsked,
                'That action does not ask you to prove who you are again.',
                "The operation {$operationId} is not one that declares a fresh proof.",
                ['operationId' => 'This operation asks for no fresh proof.'],
            );
        }
        $names = $route->parameterNames();
        $given = array_keys($pathParameters);
        sort($given);
        $wanted = $names;
        sort($wanted);
        if ($given !== $wanted) {
            return StandardRefusals::malformed(['pathParameters' => 'These are the path parameters of the operation, by name: '.($names === [] ? 'none' : implode(', ', $names)).'.']);
        }
        $client = $returnAddress === null || $token->clientId === null ? null : Client::query()->where('revoked', false)->find($token->clientId);
        if ($returnAddress !== null && (! $client instanceof Client || ! in_array($returnAddress, $client->redirect_uris, true))) {
            return new Refusal(
                RefusalCode::ReturnAddressRefused,
                'That address to come back to is not one this app registered.',
                'The returnAddress is not exactly one of the addresses the token\'s client registered.',
                ['returnAddress' => 'This is not an address the client registered.'],
            );
        }
        $recordIds = array_values(array_map(static fn (string $name): string => $pathParameters[$name], $names));
        $waiting = $returnAddress === null ? $this->waitingInDialog($token->session, $operationId, $recordIds) : null;
        if ($waiting !== null) {
            return $waiting;
        }

        return $this->database->transaction(function () use ($token, $operationId, $recordIds, $returnAddress, $state): FreshProof {
            $proof = new FreshProof([
                'sign_in_session_id' => $token->session->id,
                'operation' => $operationId,
                'record_ids' => $recordIds,
                'return_address' => $returnAddress,
                'state' => $state,
                'expires_at' => $this->now()->addSeconds($this->settings->integer(SignInSettings::FRESH_PROOF_REQUEST_SECONDS)),
                'given_at' => null,
                'given_with' => null,
            ]);
            $proof->save();

            return $proof;
        });
    }

    /**
     * A proof waiting to be given, on the browser's own session.
     *
     * @param  string  $publicId  The proof's id.
     * @param  SignInSession  $browser  The session the browser is signed in to at the sign-in pages.
     */
    #[\Override]
    public function awaiting(string $publicId, SignInSession $browser): ?FreshProof
    {
        if (! PublicId::fromText($publicId) instanceof PublicId) {
            return null;
        }
        $proof = FreshProof::query()->where('public_id', $publicId)->first();

        return $proof !== null && $this->isWaitingFor($proof, $browser) ? $proof : null;
    }

    /**
     * A proof waiting to be given, on a live session, whatever the browser's.
     *
     * @param  string  $publicId  The proof's id.
     */
    #[\Override]
    public function waiting(string $publicId): ?FreshProof
    {
        if (! PublicId::fromText($publicId) instanceof PublicId) {
            return null;
        }
        $proof = FreshProof::query()->where('public_id', $publicId)->first();
        if ($proof === null || $proof->given_at !== null || ! $proof->expires_at->greaterThan($this->now())) {
            return null;
        }
        $session = SignInSession::query()->whereKey($proof->sign_in_session_id)->first();

        return $session !== null && $this->sessions->isLive($session) ? $proof : null;
    }

    /**
     * Record that the person has proven again, after checking once more, under the proof's lock, that it
     * still waits on the browser's own session.
     *
     * @param  FreshProof  $proof  The proof.
     * @param  SignInSession  $browser  The session the browser is signed in to at the sign-in pages.
     * @param  SignInFactor  $factor  What they proved with.
     */
    #[\Override]
    public function give(FreshProof $proof, SignInSession $browser, SignInFactor $factor): FreshProof|Refusal
    {
        return $this->database->transaction(function () use ($proof, $browser, $factor): FreshProof|Refusal {
            $stored = FreshProof::query()->whereKey($proof->id)->lockForUpdate()->first();
            if ($stored === null || ! $this->isWaitingFor($stored, $browser)) {
                return StandardRefusals::notFound();
            }
            if (! $factor->isSecondFactor() && $this->secondFactors->isSetUp($browser->signedInPerson())) {
                return new Refusal(
                    RefusalCode::SecondFactorNeeded,
                    'Please confirm it is you with your second factor.',
                    'A person with a second factor set up gives a fresh proof with it (SEC-59).',
                );
            }
            $stored->given_at = $this->now();
            $stored->given_with = $factor;
            $stored->save();
            $proof->setRawAttributes($stored->getAttributes(), true);

            return $stored;
        });
    }

    /**
     * Where a proof is given.
     *
     * @param  FreshProof  $proof  The proof.
     */
    #[\Override]
    public function proofAddress(FreshProof $proof): string
    {
        return $this->pages->freshProof($proof->public_id);
    }

    /**
     * Whether a proof still waits to be given, within its time, on the browser's own live session.
     *
     * @param  FreshProof  $proof  The proof, as stored.
     * @param  SignInSession  $browser  The browser's session.
     */
    private function isWaitingFor(FreshProof $proof, SignInSession $browser): bool
    {
        if ($proof->given_at !== null || ! $proof->expires_at->greaterThan($this->now()) || $proof->sign_in_session_id !== $browser->id) {
            return false;
        }
        $session = SignInSession::query()->whereKey($proof->sign_in_session_id)->first();

        return $session !== null && $this->sessions->isLive($session);
    }

    /**
     * The newest proof a first-party frontend asked with no return address that still waits on the
     * session, for the same operation and records: what asking again answers, so a dialog drawn again
     * keeps its proof (S-21). Null where none waits.
     *
     * @param  SignInSession  $session  The token's sign-in session.
     * @param  string  $operationId  The operation.
     * @param  list<string>  $recordIds  The ids its path names, in order.
     */
    private function waitingInDialog(SignInSession $session, string $operationId, array $recordIds): ?FreshProof
    {
        $candidates = FreshProof::query()->where('sign_in_session_id', $session->id)->where('operation', $operationId)
            ->whereNull('return_address')->whereNull('given_at')->where('expires_at', '>', $this->now()->format(SignInSessionService::MOMENT_FORMAT))
            ->orderByDesc('id')->get();
        foreach ($candidates as $proof) {
            if ($proof->record_ids === $recordIds && $this->isWaitingFor($proof, $session)) {
                return $proof;
            }
        }

        return null;
    }

    /**
     * The operations that ask for a kind of fresh proof, by the names the contract gives them.
     *
     * @param  FreshProofAsked  $asked  The kind.
     * @return list<string>
     */
    private function operationsAsking(FreshProofAsked $asked): array
    {
        $operationIds = [];
        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            if ($this->operations->isOperation($route) && $this->operations->read($route)->freshProof === $asked) {
                $operationIds[] = $this->operations->read($route)->operationId;
            }
        }

        return $operationIds;
    }

    /**
     * The route of an operation, by the name the contract gives it.
     *
     * @param  string  $operationId  The operation's id.
     */
    private function routeOf(string $operationId): ?Route
    {
        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            if ($this->operations->isOperation($route) && $this->operations->operationId($route) === $operationId) {
                return $route;
            }
        }

        return null;
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
