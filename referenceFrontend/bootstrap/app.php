<?php

/*
 * Builds the reference frontend's application (`docs/reference/architecture.md`).
 *
 * As in the server, the framework's own configuration files are not merged under ours, so every value
 * the frontend runs on is one of config/*.php, which reads only MH_* variables, and there is no .env
 * file: the environment comes from compose or the host (SEC-4). The frontend has no database.
 *
 * Routes. Every page is a route in routes/web/<name>.php, each file loaded by listing the folder, in the
 * web group; a file names its own face's middleware. A later package adds a file and edits none. An
 * address no page has is answered by the fallback route, in the web group too, so its 404 page has the
 * browser's session and its mark.
 *
 * The layer every request passes through, in order: in production, a Host that is not one of the
 * frontend's own answered not found (a developer's machine answers any name, D202), the request on the
 * connector's listener marked secure, its id, the content security policy, then Laravel's web group: the mark of how an answer may be kept
 * (no-store in the admin area, private for one person's answers elsewhere) outermost, so an answer the group's own steps make carries it too, then cookies, the session (one
 * request of a browser at a time, config/session.php, never keeping a link's landing address or a
 * sign-in secret flashed for a form, and never using up what was flashed on a part's own read), the forgery check, set to send no cookie of its own, the browser's
 * handle read from its cookie and any new one written back, on the portal's pages that open a session the
 * browser's device id read from its cookie and written back (App\Http\Middleware\KeepDeviceId), the refusal of a front header that is not
 * an address, the answer of the dialog that confirms it is you, given at the kept form's own address
 * before the form's fields are put back from the session store, and, innermost, the answer to a form sent
 * from a modal (App\Http\Middleware\RespondToModal), which turns a redirect into the modal's `204` from
 * what the controller left, so no controller knows a modal exists; inside it, on a development site, the
 * list of the request's calls to the API for the development bar, which a redirect keeps for the next
 * page (App\Http\Middleware\CarryApiCalls); and, innermost, the organization's read asked for the shell of a
page, which goes in the page's first round of reads (App\Http\Middleware\AskShellReads). A request that waits too long for the lock on its
 * session is answered with the page that says to try again, never an error page. Laravel's
 * middleware that trusts proxies, trims strings and turns empty strings into nulls is left out: input is
 * read as it was sent, and only the caller-address function reads an address. Errors are Laravel's
 * handler with the pages of resources/views/errors/. A field that carries a sign-in secret is never
 * flashed back after a refused form, and a failure on a request that takes a secret is drawn as the plain
 * error page, never as the framework's development page, which prints the request's body (LOG-3,
 * App\Support\SecretFields). A failure of a request that is not a GET (a form sent) is drawn as the page
 * that says it may have gone through and to look before sending it again, never to try again, since the
 * action may have been done before the failure (API-4, R128).
 */

declare(strict_types=1);

use App\Http\Controllers\Public\ShowNotFound;
use App\Http\Middleware\AskShellReads;
use App\Http\Middleware\CarryApiCalls;
use App\Http\Middleware\CheckCallerAddress;
use App\Http\Middleware\CheckHost;
use App\Http\Middleware\ConfirmAndResume;
use App\Http\Middleware\ContentSecurityHeaders;
use App\Http\Middleware\KeepBrowserHandle;
use App\Http\Middleware\KeepDeviceId;
use App\Http\Middleware\MarkCacheControl;
use App\Http\Middleware\PreventForgery;
use App\Http\Middleware\RequireSignIn;
use App\Http\Middleware\RespondToModal;
use App\Http\Middleware\SecureOnConnector;
use App\Http\Middleware\StartBrowserSession;
use App\Http\Middleware\TraceRequest;
use App\Support\SecretFields;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Middleware\ValidatePathEncoding;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withEvents(discover: false)
    ->withRouting(
        then: function (): void {
            $files = glob(__DIR__.'/../routes/web/*.php') ?: [];
            sort($files);
            foreach ($files as $file) {
                Route::middleware('web')->group($file);
            }
            Route::middleware('web')->group(static function (): void {
                Route::fallback(ShowNotFound::class);
            });
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->use([
            CheckHost::class,
            SecureOnConnector::class,
            TraceRequest::class,
            ContentSecurityHeaders::class,
            ValidatePathEncoding::class,
            InvokeDeferredCallbacks::class,
            PreventRequestsDuringMaintenance::class,
        ]);
        $middleware->web(
            append: [KeepBrowserHandle::class, KeepDeviceId::class, CheckCallerAddress::class, ConfirmAndResume::class, RespondToModal::class, CarryApiCalls::class, AskShellReads::class],
            prepend: [MarkCacheControl::class],
            replace: [PreventRequestForgery::class => PreventForgery::class, StartSession::class => StartBrowserSession::class],
        );
        $middleware->alias([RequireSignIn::ALIAS => RequireSignIn::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(static fn (LockTimeoutException $waited): Response => new Response(view('errors.busy')->render(), 503, ['Retry-After' => '5']));
        $exceptions->dontFlash(SecretFields::KEPT_OUT);
        $exceptions->render(static function (Throwable $failure, Request $request): ?Response {
            $answeredOtherwise = $failure instanceof HttpExceptionInterface || $failure instanceof HttpResponseException
                || $failure instanceof ValidationException || $failure instanceof AuthenticationException;
            $secret = SecretFields::inRequest($request);
            if ($answeredOtherwise || (! $secret && config('app.debug') === true)) {
                return null;
            }
            if (! $request->isMethodSafe()) {
                return new Response(view('errors.mayHaveGoneThrough')->render(), 500);
            }

            return $secret ? new Response(view('errors.500')->render(), 500) : null;
        });
    })
    ->create();

$app->dontMergeFrameworkConfiguration();

return $app;
