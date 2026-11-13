<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\ActorContext;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialKind;
use App\Enums\LogContextKey;
use App\Services\Api\IdempotencyKeyStore;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\IdempotencyClaim;
use App\Support\Api\OperationDeclarations;
use App\Support\Audit\Actor;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository as Context;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step eleven of an operation (docs/design.md AUD-1, API-4): one database transaction around the
 * operation's code, with the caller set as the actor for the audit path.
 *
 * The operation and its answer run inside the transaction. A successful answer commits, keeping the
 * first answer to an idempotency key in the same transaction; any other answer, a refusal or a failure,
 * rolls everything back, so a refused call changes nothing.
 */
final readonly class WrapInTransaction
{
    /**
     * @param  ConnectionInterface  $database  The database.
     * @param  ActorContext  $actors  Who is acting, for the audit path.
     * @param  OperationDeclarations  $operations  Names the operation.
     * @param  IdempotencyKeyStore  $idempotency  Keeps the first answer to a key.
     * @param  Context  $context  Laravel's Context, which holds the request id.
     */
    public function __construct(
        private ConnectionInterface $database,
        private ActorContext $actors,
        private OperationDeclarations $operations,
        private IdempotencyKeyStore $idempotency,
        private Context $context,
    ) {}

    /**
     * Run the operation in one transaction.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The operation, and the steps after this one.
     *
     * @throws \Throwable What the commit or the rollback threw.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $actor = $this->actorFor($request);
        $this->database->beginTransaction();
        try {
            $response = $this->actors->actingAs($actor, static fn (): Response => $next($request));
        } catch (\Throwable $thrown) {
            $this->database->rollBack();

            throw $thrown;
        }
        if (! $response->isSuccessful()) {
            $this->database->rollBack();

            return $response;
        }
        $claim = IdempotencyClaim::on($request);
        if ($claim !== null) {
            $this->idempotency->keep($claim, $response);
        }
        $this->database->commit();

        return $response;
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
        $kind = match (true) {
            $caller->hasToken() => ActorKind::Person,
            $caller->credential === CredentialKind::IntegrationKey => ActorKind::IntegrationKey,
            default => ActorKind::System,
        };

        return new Actor(
            ActorOrigin::Request,
            $kind,
            $caller->credential,
            is_string($requestId) ? $requestId : null,
            personId: $caller->personId?->value,
            integrationKeyId: $kind === ActorKind::IntegrationKey ? $caller->integrationKeyId?->value : null,
            cause: $kind === ActorKind::System ? 'publicCall' : null,
            scope: $caller->scopes === [] ? null : implode(' ', array_map(static fn (TokenScope $scope): string => $scope->value, $caller->scopes)),
            operationId: $route instanceof Route ? $this->operations->operationId($route) : null,
            statedAddress: $address->statedAddress,
            connectionAddress: $address->connectionAddress,
            addressVouchedBy: $address->vouchedBy,
            vouchingIntegrationKeyId: $address->vouchingIntegrationKeyId?->value,
        );
    }
}
