<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\ActorContext;
use App\Contracts\IntegrationKeyVerifier;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\LogContextKey;
use App\Services\Api\IdempotencyKeyStore;
use App\Support\Api\AddressFacts;
use App\Support\Api\AnswerWithheld;
use App\Support\Api\Caller;
use App\Support\Api\IdempotencyClaim;
use App\Support\Api\IfMatchCheck;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PeopleAnswered;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Audit\Actor;
use Closure;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository as Context;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step eleven of an operation (docs/design.md AUD-1, API-4, SEC-59): one database transaction around
 * the operation's code, with the caller set as the actor for the audit path.
 *
 * The transaction's first statement claims the reauthentication given each time that the reauthentication step named
 * for this call ({@see ReauthenticationVerifier::claim()}). A second call holding the same reauthentication waits on that
 * claim, finds it taken once the first commits, and is answered `reauthenticationNeeded` before its code runs.
 * Its first act after the claim compares the version tag a write that declares {@see RequireIfMatch::of()}
 * sent with its record as the caller now reads it, under the record's lock held to the commit
 * ({@see IfMatchCheck}): a record changed since is refused `changedSinceRead` and the transaction rolled back
 * before the operation's code runs, so nothing is written, charged or sent (API-26).
 * The operation and its answer then run inside the transaction. A successful answer commits, keeping the
 * first answer to an idempotency key in the same transaction; any other answer, a refusal or a failure,
 * rolls everything back, the claim on a reauthentication included, so a refused call changes nothing. Where the
 * answer writer withheld the whole answer of an operation that is not public, the refusal is counted
 * against the caller once the transaction has ended ({@see AnswerWithheld}, SEC-28).
 *
 * A successful answer to a key alone, from an operation whose permission reads personal data, that held
 * people's records is an export, written on the audit path in the same transaction before it commits:
 * the key, the operation, how many people and the address the answer went to (REP-7, AUD-2, PRM-12).
 *
 * A caller with a person is the person acting, through the token it came with, named by its sign-in
 * session. A link's token that stands for an address and no person is the link acting (R56): the entry
 * names the link's sign-in session, which names the link, and no person.
 *
 * An operation that keeps its own transactions ({@see KeepsOwnTransactions}) is run with the actor set
 * and no transaction opened: it claims no reauthentication and keeps no answer, since it may declare neither, and
 * its service opens its own after its check. An operation that is first-party only
 * ({@see FirstPartyOnly}) and takes the key alone is the system's doing, with no credential, for the
 * cause `frontendSignIn`, with the address the key stated, the connection's and the key that vouched:
 * the key passes on what a person typed and is not who acted, and the first-party step refuses such a
 * call that states no address, so the key is always named (API-13, AUD-1).
 */
final readonly class WrapInTransaction
{
    /** The cause of what the system does for a call with no credential. */
    private const string PUBLIC_CALL_CAUSE = 'publicCall';

    /** The cause of what the system does for a person whose typing a first-party frontend passed on. */
    public const string PASSED_ON_CAUSE = 'frontendSignIn';

    /**
     * @param  ConnectionResolverInterface  $connections  The database. Its default connection is asked at each call.
     * @param  ActorContext  $actors  Who is acting, for the audit path.
     * @param  ReauthenticationVerifier  $reauthentications  Claims the reauthentication the call was given.
     * @param  OperationDeclarations  $operations  Names the operation.
     * @param  IdempotencyKeyStore  $idempotency  Keeps the first answer to a key.
     * @param  Context  $context  Laravel's Context, which holds the request id.
     * @param  IntegrationKeyVerifier  $keys  Records a key's export.
     * @param  RefusedPermissions  $refusals  Counts a withheld answer as a refusal.
     * @param  IfMatchCheck  $ifMatch  Compares a write's `If-Match` with its record.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ActorContext $actors,
        private ReauthenticationVerifier $reauthentications,
        private OperationDeclarations $operations,
        private IdempotencyKeyStore $idempotency,
        private Context $context,
        private IntegrationKeyVerifier $keys,
        private RefusedPermissions $refusals,
        private IfMatchCheck $ifMatch,
    ) {}

    /**
     * Run the operation in one transaction, or with none where it keeps its own.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The operation, and the steps after this one.
     *
     * @throws \Throwable What the commit or the rollback threw.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $actor = $this->actorFor($request);
        $route = $request->route();
        if ($route instanceof Route && KeepsOwnTransactions::isDeclaredOn($route)) {
            $response = $this->actors->actingAs($actor, static fn (): Response => $next($request));
            $this->countWithheld($request);

            return $response;
        }
        $this->connections->connection()->beginTransaction();
        try {
            if (! $this->reauthentications->claim()) {
                $this->connections->connection()->rollBack();

                return new RefusalResponse(StandardRefusals::reauthenticationNeeded());
            }
            $stale = $this->ifMatch->refusal($request);
            if ($stale !== null) {
                $this->connections->connection()->rollBack();

                return new RefusalResponse($stale);
            }
            $response = $this->actors->actingAs($actor, function () use ($next, $request): Response {
                $response = $next($request);
                if ($response->isSuccessful()) {
                    $this->recordKeyExport($request);
                }

                return $response;
            });
        } catch (\Throwable $thrown) {
            $this->connections->connection()->rollBack();

            throw $thrown;
        }
        if (! $response->isSuccessful()) {
            $this->connections->connection()->rollBack();
            $this->countWithheld($request);

            return $response;
        }
        $claim = IdempotencyClaim::on($request);
        if ($claim !== null) {
            $this->idempotency->keep($claim, $response, PeopleAnswered::classesOf($request), PeopleAnswered::reachedOf($request));
        }
        $this->connections->connection()->commit();

        return $response;
    }

    /**
     * Count a refusal against the caller where the answer writer withheld the whole answer of an operation
     * that is not public, as the step for records counts one for a record the caller may not reach.
     *
     * @param  Request  $request  The request, answered, with no transaction of the layer's open.
     */
    private function countWithheld(Request $request): void
    {
        $route = $request->route();
        $caller = Caller::of($request);
        if (! AnswerWithheld::of($request) || ! $route instanceof Route || $caller->isNobody() || $this->operations->read($route)->permission === null) {
            return;
        }
        $this->refusals->refusedPermission($caller->logName());
    }

    /**
     * Record the answer to a key alone as an export, where it held people's records and the operation's
     * permission reads personal data.
     *
     * @param  Request  $request  The request, answered.
     */
    private function recordKeyExport(Request $request): void
    {
        $caller = Caller::of($request);
        $route = $request->route();
        $people = PeopleAnswered::of($request);
        if ($caller->credential !== CredentialType::IntegrationKey || $caller->integrationKeyId === null || $people === 0 || ! $route instanceof Route) {
            return;
        }
        if ($this->operations->read($route)->permission?->readsPersonalData() !== true) {
            return;
        }
        $this->keys->recordExport($caller->integrationKeyId, $people, AddressFacts::of($request)->callerAddress());
    }

    /**
     * The actor of this request, from the caller and where the call came from.
     *
     * @param  Request  $request  The request.
     */
    private function actorFor(Request $request): Actor
    {
        $caller = Caller::of($request);
        $address = AddressFacts::of($request);
        $route = $request->route();
        $requestId = $this->context->get(LogContextKey::RequestId->value);
        $passedOn = $route instanceof Route && FirstPartyOnly::isDeclaredOn($route) && ! $caller->hasToken();
        $type = match (true) {
            $caller->personId !== null => ActorType::Person,
            $caller->hasToken() => ActorType::Link,
            $passedOn => ActorType::System,
            $caller->credential === CredentialType::IntegrationKey => ActorType::IntegrationKey,
            default => ActorType::System,
        };

        return new Actor(
            ActorOrigin::Request,
            $type,
            $passedOn ? CredentialType::None : $caller->credential,
            is_string($requestId) ? $requestId : null,
            personId: $caller->personId?->value,
            integrationKeyId: $type === ActorType::IntegrationKey ? $caller->integrationKeyId?->value : null,
            cause: $type === ActorType::System ? ($passedOn ? self::PASSED_ON_CAUSE : self::PUBLIC_CALL_CAUSE) : null,
            scope: $caller->scopes === [] ? null : implode(' ', array_map(static fn (TokenScope $scope): string => $scope->value, $caller->scopes)),
            operationId: $route instanceof Route ? $this->operations->operationId($route) : null,
            statedAddress: $address->statedAddress,
            connectionAddress: $address->connectionAddress,
            addressVouchedBy: $address->vouchedBy,
            vouchingIntegrationKeyId: $address->vouchingIntegrationKeyId?->value,
            signInSessionId: $type === ActorType::Person || $type === ActorType::Link ? $caller->signInSessionId?->value : null,
        );
    }
}
