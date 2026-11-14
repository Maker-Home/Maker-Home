<?php

/*
 * Builds the reference frontend's application (docs/design.md section 5.4).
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
 * The layer every request passes through, in order: the request on the connector's listener marked
 * secure, its id, the content security policy, then Laravel's web group: no-store for a signed-in person
 * outermost, so an answer the group's own steps make carries it too, then cookies, the session (one
 * request of a browser at a time, config/session.php), the forgery check, set to send no cookie of its
 * own, the refusal of a front header that is not an address, and the fields of a form sent again
 * after a fresh proof put back from the session store. A request that waits too long for the lock on its
 * session is answered with the page that says to try again, never an error page. Laravel's
 * middleware that trusts proxies, trims strings and turns empty strings into nulls is left out: input is
 * read as it was sent, and only the caller-address function reads an address. Errors are Laravel's
 * handler with the pages of resources/views/errors/.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\ShowNotFound;
use App\Http\Middleware\CheckCallerAddress;
use App\Http\Middleware\ContentSecurityHeaders;
use App\Http\Middleware\MarkNoStore;
use App\Http\Middleware\PreventForgery;
use App\Http\Middleware\RequireSignIn;
use App\Http\Middleware\ResumeAfterFreshProof;
use App\Http\Middleware\SecureOnConnector;
use App\Http\Middleware\TraceRequest;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Http\Middleware\ValidatePathEncoding;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;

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
            SecureOnConnector::class,
            TraceRequest::class,
            ContentSecurityHeaders::class,
            ValidatePathEncoding::class,
            InvokeDeferredCallbacks::class,
            PreventRequestsDuringMaintenance::class,
        ]);
        $middleware->web(
            append: [CheckCallerAddress::class, ResumeAfterFreshProof::class],
            prepend: [MarkNoStore::class],
            replace: [PreventRequestForgery::class => PreventForgery::class],
        );
        $middleware->alias([RequireSignIn::ALIAS => RequireSignIn::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(static fn (LockTimeoutException $waited): Response => new Response(view('errors.busy')->render(), 503, ['Retry-After' => '5']));
    })
    ->create();

$app->dontMergeFrameworkConfiguration();

return $app;
