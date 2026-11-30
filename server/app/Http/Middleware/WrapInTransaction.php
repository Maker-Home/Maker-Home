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
use App\Services\Database\CommitBeforeCallOut;
use App\Support\Api\AddressFacts;
use App\Support\Api\AnswerWithheld;
use App\Support\Api\Caller;
use App\Support\Api\FailedAnswer;
use App\Support\Api\IdempotencyClaim;
use App\Support\Api\IfMatchCheck;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PeopleAnswered;
use App\Support\Api\RefusalResponse;
use App\Support\Api\ResolvedPath;
use App\Support\Api\StandardRefusals;
use App\Support\Audit\Actor;
use App\Support\Database\ConcurrencyFailure;
use App\Support\Database\TransactionTry;
use Closure;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as IlluminateResponse;
use Illuminate\Log\Context\Repository as Context;
use Illuminate\Routing\Route;
use Illuminate\Support\Collection;
use Psr\Log\LoggerInterface;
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
 * rolls everything back, the claim on a reauthentication included, so a refused call changes nothing. An
 * operation that must call out once its change is saved commits it itself ({@see CommitBeforeCallOut}), after
 * every refusal it can give first; its answer is then given as it is, with no commit and no rollback. Where the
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
 * A try is everything above, from the transaction's start to its commit. One the database ended for a deadlock
 * or a serialization failure, thrown here, carried on the answer the router made of a failure thrown inside,
 * or at the commit, is rolled back and run again whole, up to {@see TransactionTry::TRIES} tries and with no
 * wait (API-28), unless it called a plugin or wrote what a rollback keeps, which a second try would repeat,
 * or work ran once the database committed ({@see TransactionTry}): a try is run again only while its
 * transaction is known to have been rolled back whole. Before a try run again the request is put back as it
 * stood before the first: its attributes, the mark of a failed answer, the caller, whose kept permissions are
 * asked again, and the path's records as they were resolved, whether each exists among them, with each model a
 * record that is not one holds and each model a loaded relation holds. A pending reauthentication is claimed
 * again, and a count asked in the try that was rolled back is dropped. Each try run again is one warning in the
 * log. The last try's failure, a refusal, any other failure and a wait for a lock that ran out are answered as
 * they are. Whether work after the commit failed is forgotten as the call begins and once it has ended, so no
 * later call in the same process reads it.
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
     * @param  TransactionTry  $tries  The try open now, and whether it may be run again.
     * @param  LoggerInterface  $log  The log, told of each try run again.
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
        private TransactionTry $tries,
        private LoggerInterface $log,
    ) {}

    /**
     * Run the operation in one transaction, or with none where it keeps its own, and run the whole try again
     * where the database stopped it for a deadlock or a serialization failure and it may be run again.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The operation, and the steps after this one.
     *
     * @throws \Throwable What the operation, the commit or the rollback threw, and was not run again for.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $this->tries->reset();
        $actor = $this->actorFor($request);
        $route = $request->route();
        if ($route instanceof Route && KeepsOwnTransactions::isDeclaredOn($route)) {
            AnswerWithheld::begin($request);
            $response = $this->actors->actingAs($actor, static fn (): Response => $next($request));
            $this->countWithheld($request);

            return $response;
        }
        $attributes = $request->attributes->all();
        $records = $this->pathRecordsOf($request);
        try {
            for ($try = 1; ; $try++) {
                if ($try > 1) {
                    $this->startClean($request, $attributes, $records);
                }
                AnswerWithheld::begin($request);
                $this->tries->begin($try);
                $response = $this->attempt($request, $next, $actor);
                if ($response !== null) {
                    return $response;
                }
            }
        } finally {
            $this->tries->end();
        }
    }

    /**
     * Forget all of the call once it has been answered, so that a later call in the same process that fails
     * before it reaches this step is never answered by what this one left.
     *
     * @param  Request  $request  The request.
     * @param  Response  $response  Its answer.
     */
    public function terminate(Request $request, Response $response): void
    {
        $this->tries->reset();
    }

    /**
     * One try: begin, the claim, the `If-Match` check, the operation with its export entry, keeping the
     * idempotency answer, and the commit. A try that ended with a failure it is run again for is rolled back
     * and answers null.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The operation, and the steps after this one.
     * @param  Actor  $actor  Who is acting.
     *
     * @throws \Throwable What the operation, the commit or the rollback threw, where the try is not run again.
     */
    private function attempt(Request $request, Closure $next, Actor $actor): ?Response
    {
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
            if ($this->rollBackFor($request, $thrown)) {
                return null;
            }

            throw $thrown;
        }
        if ($this->tries->committed()) {
            // The operation committed before a call out, so what it answers stands as it is.
            return $response;
        }
        if (! $response->isSuccessful()) {
            if ($this->rollBackFor($request, self::failureCarriedBy($response))) {
                return null;
            }
            $this->countWithheld($request);

            return $response;
        }
        try {
            $claim = IdempotencyClaim::on($request);
            if ($claim !== null) {
                $this->idempotency->keep($claim, $response, PeopleAnswered::classesOf($request), PeopleAnswered::reachedOf($request));
            }
            $this->connections->connection()->commit();
        } catch (\Throwable $thrown) {
            if ($this->rollBackFor($request, $thrown)) {
                return null;
            }

            throw $thrown;
        }

        return $response;
    }

    /**
     * Roll the try back, and say whether it is run again: where it ended with a deadlock or a serialization
     * failure, is not the last, and did nothing a rollback does not undo. A try run again is logged once, at
     * warning, and what waits for the rollback to count it is dropped, since the next try asks it again.
     *
     * @param  Request  $request  The request.
     * @param  ?\Throwable  $failure  What the try ended with; null for an answer that is not a failure.
     *
     * @throws \Throwable What the rollback threw.
     */
    private function rollBackFor(Request $request, ?\Throwable $failure): bool
    {
        if ($failure === null || ! $this->tries->runsAgainAfter($failure)) {
            $this->connections->connection()->rollBack();

            return false;
        }
        $this->tries->endToRunAgain(function (): void {
            $this->connections->connection()->rollBack();
        });
        $route = $request->route();
        $this->log->warning('A write was run again after the database stopped it', [
            'operationId' => $route instanceof Route ? $this->operations->operationId($route) : null,
            'try' => $this->tries->number() + 1,
            'sqlState' => ConcurrencyFailure::sqlStateOf($failure),
        ]);

        return true;
    }

    /**
     * Put the request back as it stood before the first try, for a try run again: its attributes as they were,
     * the mark of a failed answer cleared, the caller as a copy, so that what was kept of the caller's
     * permissions in a try is asked again, and each model the path's records hold as it was resolved, which a try
     * may have changed in place: its attributes, the original ones its dirty check compares with, its relations, whether
     * it exists, which `save()` and `delete()` read to choose their statement, and whether it was just made.
     *
     * @param  Request  $request  The request.
     * @param  array<string, mixed>  $attributes  Its attributes before the first try.
     * @param  list<array{record: Model, attributes: array<string, mixed>, original: array<string, mixed>, relations: array<string, mixed>, exists: bool, wasRecentlyCreated: bool}>  $records  Each model the path's records hold, as resolved.
     */
    private function startClean(Request $request, array $attributes, array $records): void
    {
        $request->attributes->replace($attributes);
        FailedAnswer::clear($request);
        $caller = Caller::of($request);
        (clone $caller)->keepOn($request);
        foreach ($records as $kept) {
            $record = $kept['record'];
            $record->setRawAttributes($kept['original'], true);
            $record->setRawAttributes($kept['attributes']);
            $record->setRelations($kept['relations']);
            $record->exists = $kept['exists'];
            $record->wasRecentlyCreated = $kept['wasRecentlyCreated'];
        }
    }

    /**
     * The Eloquent models the path's records hold, each with its own state as resolved.
     *
     * @param  Request  $request  The request.
     * @return list<array{record: Model, attributes: array<string, mixed>, original: array<string, mixed>, relations: array<string, mixed>, exists: bool, wasRecentlyCreated: bool}>
     */
    private function pathRecordsOf(Request $request): array
    {
        $kept = [];
        /** @var \SplObjectStorage<object, null> $seen */
        $seen = new \SplObjectStorage;
        foreach (ResolvedPath::find($request)->records ?? [] as $record) {
            array_push($kept, ...self::modelsIn($record, $seen));
        }

        return $kept;
    }

    /**
     * Each model a value holds, with its own state as it stands: the value where it is a model, the models in the
     * public properties of a record that is not one, and the models a model's loaded relations hold, at any depth
     * and each once.
     *
     * @param  object|array<mixed>|scalar|null  $value  A record of the path, or a value it holds.
     * @param  \SplObjectStorage<object, null>  $seen  The objects already walked.
     * @return list<array{record: Model, attributes: array<string, mixed>, original: array<string, mixed>, relations: array<string, mixed>, exists: bool, wasRecentlyCreated: bool}>
     */
    private static function modelsIn(mixed $value, \SplObjectStorage $seen): array
    {
        if (is_object($value)) {
            if ($seen->offsetExists($value)) {
                return [];
            }
            $seen->offsetSet($value);
        }
        $kept = [];
        if ($value instanceof Model) {
            $kept[] = [
                'record' => $value,
                'attributes' => $value->getAttributes(),
                'original' => $value->getRawOriginal(),
                'relations' => $value->getRelations(),
                'exists' => $value->exists,
                'wasRecentlyCreated' => $value->wasRecentlyCreated,
            ];
            $held = $value->getRelations();
        } elseif (is_array($value) || $value instanceof Collection) {
            $held = $value;
        } elseif (is_object($value)) {
            $held = get_object_vars($value);
        } else {
            return [];
        }
        foreach ($held as $inside) {
            array_push($kept, ...self::modelsIn($inside, $seen));
        }

        return $kept;
    }

    /**
     * The failure an answer that is not successful carries, where the router answered one thrown inside
     * the transaction; null for a refusal.
     *
     * @param  Response  $response  The answer.
     */
    private static function failureCarriedBy(Response $response): ?\Throwable
    {
        $failure = $response instanceof JsonResponse || $response instanceof IlluminateResponse ? $response->exception : null;

        return $failure instanceof \Throwable ? $failure : null;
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
