<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\FreshProofVerifier;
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
 * browser's token whose scope can give one; a personal token never has one. One given within the
 * setting's seconds is a recent proof, whatever it was asked for. One asked for an operation that asks
 * each time counts for one call of that operation on exactly the records it was asked for, once: the
 * API layer's step names it here, and the claim that it is used is written as that call's transaction
 * commits ({@see usePending()}), so a call refused or failed after the step leaves the proof unused. Two
 * calls racing for one proof both pass the step, and the second commit finds the claim taken and fails,
 * rolling its call back.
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
        $given = FreshProof::query()->where('sign_in_session_id', $session->id)->whereNotNull('given_at')
            ->where('given_at', '>=', $this->now()->subSeconds($this->settings->integer(SignInSettings::FRESH_PROOF_SECONDS))->format(SignInSessionService::MOMENT_FORMAT));
        if ($asked === FreshProofAsked::Recent) {
            return $given->exists();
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
     * Mark every proof the call named as used, inside its transaction as it commits.
     *
     * @throws \RuntimeException When another call used one first; the transaction is then rolled back.
     */
    public function usePending(): void
    {
        $proofIds = $this->pending->take();
        if ($proofIds === []) {
            return;
        }
        $now = $this->now()->format(SignInSessionService::MOMENT_FORMAT);
        $rows = array_map(static fn (int $proofId): array => ['fresh_proof_id' => $proofId, 'used_at' => $now], $proofIds);
        $written = $this->working->write(WorkingTable::FreshProofUses, static fn (Builder $uses): int => $uses->insertOrIgnore($rows));
        if ($written !== count($rows)) {
            throw new \RuntimeException('A fresh proof given for one call was used by another call first.');
        }
    }

    /**
     * Forget the proofs named, when the call's transaction rolls back or the call ends.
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
     * @param  string  $returnAddress  Where to send the browser back.
     * @param  string  $state  The client's value.
     */
    #[\Override]
    public function request(CurrentAccessToken $token, string $operationId, array $pathParameters, string $returnAddress, string $state): FreshProof|Refusal
    {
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
        $client = $token->clientId === null ? null : Client::query()->where('revoked', false)->find($token->clientId);
        if (! $client instanceof Client || ! in_array($returnAddress, $client->redirect_uris, true)) {
            return new Refusal(
                RefusalCode::ReturnAddressRefused,
                'That address to come back to is not one this app registered.',
                'The returnAddress is not exactly one of the addresses the token\'s client registered.',
                ['returnAddress' => 'This is not an address the client registered.'],
            );
        }
        $recordIds = array_map(static fn (string $name): string => $pathParameters[$name], $names);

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
     * A proof waiting to be given.
     *
     * @param  string  $publicId  The proof's id.
     */
    #[\Override]
    public function awaiting(string $publicId): ?FreshProof
    {
        if (! PublicId::fromText($publicId) instanceof PublicId) {
            return null;
        }
        $proof = FreshProof::query()->where('public_id', $publicId)->whereNull('given_at')
            ->where('expires_at', '>', $this->now()->format(SignInSessionService::MOMENT_FORMAT))->first();
        if ($proof === null) {
            return null;
        }
        $session = SignInSession::query()->whereKey($proof->sign_in_session_id)->first();

        return $session !== null && $this->sessions->isLive($session) ? $proof : null;
    }

    /**
     * Record that the person has proven again.
     *
     * @param  FreshProof  $proof  The proof.
     * @param  SignInFactor  $factor  What they proved with.
     */
    #[\Override]
    public function give(FreshProof $proof, SignInFactor $factor): FreshProof
    {
        return $this->database->transaction(function () use ($proof, $factor): FreshProof {
            $proof->given_at = $this->now();
            $proof->given_with = $factor;
            $proof->save();

            return $proof;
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
