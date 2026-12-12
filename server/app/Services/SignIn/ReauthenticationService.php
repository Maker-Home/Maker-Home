<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\People\SecondFactorStates;
use App\Contracts\ReauthenticationVerifier;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\ReauthenticationRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\Reauthentication as ReauthenticationAsked;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CredentialType;
use App\Enums\SignIn\SignInFactor;
use App\Enums\WorkingTable;
use App\Models\SignIn\Client;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Services\Audit\WorkingStore;
use App\Services\SignInPages\DevelopmentSignIns;
use App\Services\SignInPages\Reauthenticating;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclaration;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\SignIn\CurrentAccessToken;
use App\Support\SignIn\PendingReauthenticationUses;
use App\Support\SignIn\ReauthenticationSwitch;
use App\Support\SignIn\SignInPageAddresses;
use App\Support\SignIn\SignInSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Psr\Clock\ClockInterface;

/**
 * Reauthentications (docs/design.md SEC-59, API-13, API-14, API-24): the one place a reauthentication is asked for,
 * given and counted.
 *
 * A reauthentication is recorded on the sign-in session of the token the call is made with. It counts only for a
 * browser's token whose scope can give one. A live personal token stands for one of either type, since a
 * script cannot answer a prompt and the token is its person's own sign-in (API-18), and so does a key that
 * calls alone, which does whatever its permissions allow (API-22, PRM-14); nothing is recorded or claimed
 * for either. A key beside a person's token is that person's call, and is asked as the token is. A link's token and a hand-over's never have one. One asked for an operation
 * that asks for a recent reauthentication, and given within the setting's seconds, is a recent reauthentication for every such
 * operation. One asked for an operation that asks each time counts for one call of that operation on
 * exactly the records it was asked for, once, within its own shorter setting, and never as a recent
 * reauthentication: the API layer's step names it here, and the call claims it as the first statement of its own
 * transaction ({@see claim()}), so a call
 * refused or failed afterwards rolls the claim back and leaves the reauthentication unused. Of two calls racing for
 * one reauthentication, the second waits on the first one's claim, finds it taken once that commits, and is refused
 * before its code runs.
 *
 * A reauthentication is given only by the browser signed in to the reauthentication's own session, while it still waits, and
 * only with a factor that person may prove with: a second factor where they have one set up, and
 * otherwise their password or a new emailed link (SEC-59), as by everyone on a development machine, where
 * the second factor is stood in for ({@see DevelopmentSignIns}, OPS-37). One asked with a return address is given on
 * the server's reauthentication pages; one asked with none, by a first-party frontend for its own dialog, is given
 * only through that frontend's operations ({@see Reauthenticating}).
 *
 * While the install does not ask a reauthentication ({@see ReauthenticationSwitch}), one that counts is there for
 * every caller and every operation, and the call has nothing to claim: nothing is read or written for it.
 */
final readonly class ReauthenticationService implements ReauthenticationRepository, ReauthenticationVerifier
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  ClockInterface  $clock  The time now.
     * @param  SettingsReader  $settings  How long a reauthentication counts and waits.
     * @param  SignInSessionRepository  $sessions  Whether the reauthentication's session is live.
     * @param  WorkingStore  $working  The claims that a reauthentication was used.
     * @param  PendingReauthenticationUses  $pending  The reauthentications the current call will use.
     * @param  Router  $router  The operations, to find the one a reauthentication is asked for.
     * @param  OperationDeclarations  $operations  What each operation declares.
     * @param  SignInPageAddresses  $pages  Where a reauthentication is given.
     * @param  SecondFactorStates  $secondFactors  Whether a person proves with a second factor.
     * @param  ReauthenticationSwitch  $switch  Whether a reauthentication is asked at all.
     * @param  DevelopmentSignIns  $development  Whether the second factor is stood in for here.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ClockInterface $clock,
        private SettingsReader $settings,
        private SignInSessionRepository $sessions,
        private WorkingStore $working,
        private PendingReauthenticationUses $pending,
        private Router $router,
        private OperationDeclarations $operations,
        private SignInPageAddresses $pages,
        private SecondFactorStates $secondFactors,
        private ReauthenticationSwitch $switch,
        private DevelopmentSignIns $development,
    ) {}

    /**
     * Whether a reauthentication that counts is there for this call; one for `each` is named to be used. Always
     * there, and nothing named, while no reauthentication is asked.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  ReauthenticationAsked  $asked  `each`, or `recent` and `recentForOthers` alike: a recent one.
     * @param  string  $operationId  The operation.
     * @param  list<string>  $recordIds  The ids in its path, in order.
     */
    #[\Override]
    public function hasReauthentication(Caller $caller, ReauthenticationAsked $asked, string $operationId, array $recordIds): bool
    {
        if (! $this->switch->isOn()) {
            return true;
        }
        // A key alone cannot answer a prompt either: it stands for a reauthentication of either type.
        if ($caller->credential === CredentialType::IntegrationKey && $caller->integrationKeyId !== null && $caller->scopes === []) {
            return true;
        }
        if (! in_array($caller->credential, [CredentialType::Token, CredentialType::PersonalToken], true) || $caller->signInSessionId === null) {
            return false;
        }
        foreach ($caller->scopes as $scope) {
            if (! $scope->canReauthenticate()) {
                return false;
            }
        }
        $session = $this->sessions->findLive($caller->signInSessionId->value);
        if ($session === null) {
            return false;
        }
        // A script cannot answer a prompt: a live personal token stands for a reauthentication of either type.
        if ($caller->credential === CredentialType::PersonalToken) {
            return $session->isPersonalToken();
        }
        $recent = $asked === ReauthenticationAsked::Recent || $asked === ReauthenticationAsked::RecentForOthers;
        $within = $recent ? SignInSettings::REAUTHENTICATION_SECONDS : SignInSettings::ONE_CALL_REAUTHENTICATION_SECONDS;
        $given = Reauthentication::query()->where('sign_in_session_id', $session->id)->whereNotNull('given_at')
            ->where('given_at', '>=', $this->now()->subSeconds($this->settings->integer($within))->format(SignInSessionService::MOMENT_FORMAT));
        if ($recent) {
            return $given->whereIn('operation', $this->operationsAsking(ReauthenticationAsked::Recent))->exists();
        }
        $candidates = $given->where('operation', $operationId)
            ->whereNotExists(static fn (Builder $used): Builder => $used->from(WorkingTable::ReauthenticationUses->value)->whereColumn('reauthentication_uses.reauthentication_id', 'reauthentications.id'))
            ->orderBy('given_at')->get();
        foreach ($candidates as $reauthentication) {
            if ($reauthentication->record_ids === $recordIds) {
                $this->pending->add($reauthentication->id);

                return true;
            }
        }

        return false;
    }

    /**
     * Claim every reauthentication the call named as used, as the first statement of its transaction. A claim
     * another call holds is waited on: the database holds the second insert of a key until the first
     * transaction ends. Nothing is claimed while no reauthentication is asked. The ids stay named until the call
     * ends ({@see forgetPending()}), so a try run again after its rollback claims them again (API-28).
     */
    #[\Override]
    public function claim(): bool
    {
        if (! $this->switch->isOn()) {
            return true;
        }
        $reauthenticationIds = $this->pending->all();
        if ($reauthenticationIds === []) {
            return true;
        }
        $now = $this->now()->format(SignInSessionService::MOMENT_FORMAT);
        $rows = array_map(static fn (int $reauthenticationId): array => ['reauthentication_id' => $reauthenticationId, 'used_at' => $now], $reauthenticationIds);

        return $this->working->write(WorkingTable::ReauthenticationUses, static fn (Builder $uses): int => $uses->insertOrIgnore($rows)) === count($rows);
    }

    /**
     * Forget the reauthentications named, when the call ends.
     */
    public function forgetPending(): void
    {
        $this->pending->take();
    }

    /**
     * Ask for a reauthentication, for an operation that declares one or that asks a recent one in its own
     * code in some cases ({@see OperationDeclaration::mayAskReauthentication()}).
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
    public function request(CurrentAccessToken $token, string $operationId, array $pathParameters, ?string $returnAddress = null, ?string $state = null): Reauthentication|Refusal
    {
        if (($returnAddress === null) !== ($state === null)) {
            throw new \LogicException('A reauthentication is asked with a return address and a state, or with neither.');
        }
        $route = $this->routeOf($operationId);
        if ($route === null || ! $this->operations->read($route)->mayAskReauthentication()) {
            return new Refusal(
                RefusalCode::NoReauthenticationAsked,
                'That action does not ask you to prove who you are again.',
                "The operation {$operationId} is not one that declares a reauthentication.",
                ['operationId' => 'This operation asks for no reauthentication.'],
            );
        }
        $names = $route->parameterNames();
        $given = array_keys($pathParameters);
        sort($given);
        $wanted = $names;
        sort($wanted);
        if ($given !== $wanted) {
            return StandardRefusals::invalidArgument(['pathParameters' => 'These are the path parameters of the operation, by name: '.($names === [] ? 'none' : implode(', ', $names)).'.']);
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

        return $this->connections->connection()->transaction(function () use ($token, $operationId, $recordIds, $returnAddress, $state): Reauthentication {
            $reauthentication = new Reauthentication([
                'sign_in_session_id' => $token->session->id,
                'operation' => $operationId,
                'record_ids' => $recordIds,
                'return_address' => $returnAddress,
                'state' => $state,
                'expires_at' => $this->now()->addSeconds($this->settings->integer(SignInSettings::REAUTHENTICATION_REQUEST_SECONDS)),
                'given_at' => null,
                'given_with' => null,
            ]);
            $reauthentication->save();

            return $reauthentication;
        });
    }

    /**
     * A reauthentication waiting to be given, on the browser's own session.
     *
     * @param  string  $publicId  The reauthentication's id.
     * @param  SignInSession  $browser  The session the browser is signed in to at the sign-in pages.
     */
    #[\Override]
    public function findPendingForBrowser(string $publicId, SignInSession $browser): ?Reauthentication
    {
        if (! PublicId::fromText($publicId) instanceof PublicId) {
            return null;
        }
        $reauthentication = Reauthentication::query()->where('public_id', $publicId)->first();

        return $reauthentication !== null && $this->isWaitingFor($reauthentication, $browser) ? $reauthentication : null;
    }

    /**
     * A reauthentication waiting to be given, on a live session, whatever the browser's.
     *
     * @param  string  $publicId  The reauthentication's id.
     */
    #[\Override]
    public function findPending(string $publicId): ?Reauthentication
    {
        if (! PublicId::fromText($publicId) instanceof PublicId) {
            return null;
        }
        $reauthentication = Reauthentication::query()->where('public_id', $publicId)->first();
        if ($reauthentication === null || $reauthentication->given_at !== null || ! $reauthentication->expires_at->greaterThan($this->now())) {
            return null;
        }
        $session = SignInSession::query()->whereKey($reauthentication->sign_in_session_id)->first();

        return $session !== null && $this->sessions->isLive($session) ? $reauthentication : null;
    }

    /**
     * Record that the person has proven again, after checking once more, under the reauthentication's lock, that it
     * still waits on the browser's own session.
     *
     * @param  Reauthentication  $reauthentication  The reauthentication.
     * @param  SignInSession  $browser  The session the browser is signed in to at the sign-in pages.
     * @param  SignInFactor  $factor  What they proved with.
     */
    #[\Override]
    public function grant(Reauthentication $reauthentication, SignInSession $browser, SignInFactor $factor): Reauthentication|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($reauthentication, $browser, $factor): Reauthentication|Refusal {
            $stored = Reauthentication::query()->whereKey($reauthentication->id)->lockForUpdate()->first();
            if ($stored === null || ! $this->isWaitingFor($stored, $browser)) {
                return StandardRefusals::notFound();
            }
            if (! $factor->isSecondFactor() && ! $this->development->standsInForSecondFactor() && $this->secondFactors->isSetUp($browser->signedInPerson())) {
                return new Refusal(
                    RefusalCode::SecondFactorNeeded,
                    'Please confirm it is you with your second factor.',
                    'A person with a second factor set up gives a reauthentication with it (SEC-59).',
                );
            }
            $stored->given_at = $this->now();
            $stored->given_with = $factor;
            $stored->save();
            $reauthentication->setRawAttributes($stored->getAttributes(), true);

            return $stored;
        });
    }

    /**
     * Where a reauthentication is given.
     *
     * @param  Reauthentication  $reauthentication  The reauthentication.
     */
    #[\Override]
    public function getReauthenticationUrl(Reauthentication $reauthentication): string
    {
        return $this->pages->reauthentication($reauthentication->public_id);
    }

    /**
     * Whether a reauthentication still waits to be given, within its time, on the browser's own live session.
     *
     * @param  Reauthentication  $reauthentication  The reauthentication, as stored.
     * @param  SignInSession  $browser  The browser's session.
     */
    private function isWaitingFor(Reauthentication $reauthentication, SignInSession $browser): bool
    {
        if ($reauthentication->given_at !== null || ! $reauthentication->expires_at->greaterThan($this->now()) || $reauthentication->sign_in_session_id !== $browser->id) {
            return false;
        }
        $session = SignInSession::query()->whereKey($reauthentication->sign_in_session_id)->first();

        return $session !== null && $this->sessions->isLive($session);
    }

    /**
     * The newest reauthentication a first-party frontend asked with no return address that still waits on the
     * session, for the same operation and records: what asking again answers, so a dialog drawn again
     * keeps its reauthentication (S-21). Null where none waits.
     *
     * @param  SignInSession  $session  The token's sign-in session.
     * @param  string  $operationId  The operation.
     * @param  list<string>  $recordIds  The ids its path names, in order.
     */
    private function waitingInDialog(SignInSession $session, string $operationId, array $recordIds): ?Reauthentication
    {
        $candidates = Reauthentication::query()->where('sign_in_session_id', $session->id)->where('operation', $operationId)
            ->whereNull('return_address')->whereNull('given_at')->where('expires_at', '>', $this->now()->format(SignInSessionService::MOMENT_FORMAT))
            ->orderByDesc('id')->get();
        foreach ($candidates as $reauthentication) {
            if ($reauthentication->record_ids === $recordIds && $this->isWaitingFor($reauthentication, $session)) {
                return $reauthentication;
            }
        }

        return null;
    }

    /**
     * The operations that ask for a type of reauthentication, by the names the contract gives them. Those that ask
     * a recent one of others alone are counted with those that ask a recent one, since what they are given is one,
     * and so are those that ask a recent one in their own code in some cases
     * ({@see OperationDeclaration::asksRecentInSomeCases()}).
     *
     * @param  ReauthenticationAsked  $asked  The type.
     * @return list<string>
     */
    private function operationsAsking(ReauthenticationAsked $asked): array
    {
        $asking = $asked === ReauthenticationAsked::Recent ? [ReauthenticationAsked::Recent, ReauthenticationAsked::RecentForOthers] : [$asked];
        $operationIds = [];
        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            if (! $this->operations->isOperation($route)) {
                continue;
            }
            $declared = $this->operations->read($route);
            // An operation that asks a recent one in its own code in some cases is given a recent one.
            if (in_array($declared->reauthentication, $asking, true) || ($asked === ReauthenticationAsked::Recent && $declared->asksRecentInSomeCases())) {
                $operationIds[] = $declared->operationId;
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
