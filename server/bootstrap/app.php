<?php

/*
 * Builds the server application, with the API layer (docs/design.md section 5.2, SEC-47).
 *
 * Two departures from Laravel's skeleton hold for every package. The framework's own configuration
 * files are not merged under ours, so a value the server runs on is one of config/*.php and reads only
 * MH_* variables; a setting a framework part needs is added to those files. And there is no .env file:
 * the environment comes from compose or the host (docs/design.md SEC-4).
 *
 * Routes. An operation is a route in routes/api/<part>.php, one file per part, every file loaded by
 * listing the folder, under /api/v1 and in the `api` group; a file named routes/api/frontend*.php is
 * loaded under the first-party step as well (App\Support\Api\ApiRouteFiles). A sign-in page is a route in
 * routes/signIn/<part>.php, loaded the same way; each such file names its own middleware.
 *
 * The layer is middleware, and its order is fixed here and nowhere else. Every request first: a
 * request on the connector's listener marked secure (it came to the front over HTTPS), the
 * rewriting of an answer at one of the two OAuth addresses into OAuth's terms, its id and log line, the origin rule (any origin may read a public operation's answer, and none another's), the time limit, no-store, for a
 * request that came with no TLS on a listener not named `direct` the refusal of anything but the three
 * calls of legacy hardware (App\Support\Api\PlainHttp, SEC-68), which is answered as every answer is, the size limit, and the connection. Laravel's middleware that
 * trusts proxies, trims strings and turns empty strings into nulls is not in the list: input is checked
 * as sent, and only the caller-address function reads an address. Then, for an operation, in the order
 * of the priority list: for an operation called with a safe method the request's memo of what it reads
 * (App\Support\Api\RequestMemo), who the caller is, the caller's address, for a key that has allowed networks
 * those networks, for a request held to the rule of legacy hardware that rule, the rate limit by the call's source,
 * for an operation that is first-party only the first-party step (which holds the browser's session for
 * the rest), the scope, for an operation that changes how its caller's own person signs in or makes a
 * credential the closure of a personal token and a key alone, the permission, for an operation that does
 * not yet record a key as who did it the answer to a key alone, the path's records, the permission for each, for an operation
 * whose limit is also counted by target the target it names (counted only once the caller is known to be
 * allowed, so nobody who may not make the call can hold a target over its number, and read as sent, since
 * the input is checked next), the input, for an
 * operation refused without an idempotency key the refusal of a call that carries none, for a write that
 * takes its record's version tag the refusal of a call that carries none or one of another form, a repeat that
 * has a kept answer (answered with it, under the idempotency key), the reauthentication, one transaction (which claims a
 * reauthentication given each time as its first statement, then compares the version tag a write sent with its
 * record under the record's lock, and keeps a new answer to an idempotency key, and runs all of that again,
 * up to three tries, when the database stopped it for a deadlock or a serialization failure), unless
 * the operation keeps its own, and the operation's own declarations of its refusals and status. The answer
 * itself is written where Laravel turns the controller's return value into a response
 * (App\Support\Api\ResponseWriter). Laravel's own exceptions leave in the same envelope.
 */

declare(strict_types=1);

use App\Http\Middleware\AddServerTiming;
use App\Http\Middleware\ChangesCredentials;
use App\Http\Middleware\CheckConnection;
use App\Http\Middleware\CheckInput;
use App\Http\Middleware\CheckKeyNetwork;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckPlainHttpCaller;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckRecordPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\CountTarget;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\FirstPartyOnly;
use App\Http\Middleware\IdentifyCaller;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\KeepRequestMemo;
use App\Http\Middleware\KeepsOwnTransactions;
use App\Http\Middleware\LimitPlainHttp;
use App\Http\Middleware\LimitRequestSize;
use App\Http\Middleware\LimitRequestTime;
use App\Http\Middleware\MarkNoStore;
use App\Http\Middleware\NoKeyYet;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RefuseUnknownInputIds;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\ResolveCallerAddress;
use App\Http\Middleware\ResolveInputIds;
use App\Http\Middleware\ResolvePathRecords;
use App\Http\Middleware\RespondToOrigins;
use App\Http\Middleware\RespondToPracticeSession;
use App\Http\Middleware\SecureOnConnector;
use App\Http\Middleware\SetResponseStatus;
use App\Http\Middleware\SignIn\RespondInOAuthTerms;
use App\Http\Middleware\TraceRequest;
use App\Http\Middleware\WrapInTransaction;
use App\Support\Api\ApiRouteFiles;
use App\Support\Api\ExceptionResponses;
use App\Support\Api\OperationDeclarations;
use App\Support\Database\TransactionTry;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Http\Middleware\ValidatePathEncoding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

$app = Application::configure(basePath: dirname(__DIR__))
    // Each part registers its listeners in its own service provider; discovery would register them twice.
    ->withEvents(discover: false)
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        then: function (): void {
            app(ApiRouteFiles::class)->load(__DIR__.'/../routes/api');
            $files = glob(__DIR__.'/../routes/signIn/*.php') ?: [];
            sort($files);
            foreach ($files as $file) {
                Route::group([], $file);
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->use([
            AddServerTiming::class,
            SecureOnConnector::class,
            RespondInOAuthTerms::class,
            TraceRequest::class,
            RespondToOrigins::class,
            LimitRequestTime::class,
            MarkNoStore::class,
            LimitPlainHttp::class,
            LimitRequestSize::class,
            CheckConnection::class,
            ValidatePathEncoding::class,
            InvokeDeferredCallbacks::class,
            PreventRequestsDuringMaintenance::class,
        ]);
        $middleware->group(OperationDeclarations::GROUP, [
            KeepRequestMemo::class,
            IdentifyCaller::class,
            ResolveCallerAddress::class,
            CheckKeyNetwork::class,
            CheckPlainHttpCaller::class,
            ResolvePathRecords::class,
            CheckRecordPermission::class,
            CheckInput::class,
            ResolveInputIds::class,
            RespondToPracticeSession::class,
            WrapInTransaction::class,
            RefuseUnknownInputIds::class,
        ]);
        $middleware->priority([
            KeepRequestMemo::class,
            IdentifyCaller::class,
            ResolveCallerAddress::class,
            CheckKeyNetwork::class,
            CheckPlainHttpCaller::class,
            RateLimit::class,
            FirstPartyOnly::class,
            CheckScope::class,
            ChangesCredentials::class,
            CheckPermission::class,
            NoKeyYet::class,
            ResolvePathRecords::class,
            CheckRecordPermission::class,
            CountTarget::class,
            CheckInput::class,
            RequireIdempotencyKey::class,
            RequireIfMatch::class,
            ResolveInputIds::class,
            RespondToPracticeSession::class,
            KeepIdempotency::class,
            CheckReauthentication::class,
            WrapInTransaction::class,
            KeepsOwnTransactions::class,
            RefuseUnknownInputIds::class,
            DeclareRefusals::class,
            SetResponseStatus::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A failure the transaction step runs its write again after is not reported; its warning says so (API-28).
        $exceptions->dontReportWhen(static fn (Throwable $exception): bool => app(TransactionTry::class)->runsAgainAfter($exception));
        $exceptions->render(fn (Throwable $exception, Request $request): ?Response => app(ExceptionResponses::class)->render($exception, $request));
    })
    ->create();

$app->dontMergeFrameworkConfiguration();

return $app;
