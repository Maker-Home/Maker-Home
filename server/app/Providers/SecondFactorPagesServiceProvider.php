<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\SignIn\SecondFactorStep;
use App\Services\SecondFactorPages\SecondFactorPagesStep;
use App\Services\SecondFactorPages\SignInPresses;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\ViewErrorBag;

/**
 * The second factor's pages (docs/design.md API-13, SEC-2, SEC-21, SEC-59, SEC-61, OPS-31, D117, D170):
 * the step after the first factor, in a sign-in, a reauthentication and before a change on the security page,
 * and the pages where a person sets up and removes their second factors. Their routes are
 * `routes/signIn/secondFactor.php`, in the sign-in pages' own group, and their one script is
 * `public/assets/signIn/passkey.js`.
 *
 * The part binds the step after the first factor that the sign-in pages ask ({@see SecondFactorStep}),
 * made afresh wherever it is asked for, since it holds nothing of its own.
 *
 * One browser's requests to the pages and to the authorization address are answered one at a time, each
 * holding a lock on the browser's session (config/session.php, R128). A request that waited its time for
 * the one before it is answered with a page that says to try again, and nothing is checked, counted or
 * kept: it is an expected answer, not a failure for the error log.
 */
final class SecondFactorPagesServiceProvider extends ServiceProvider
{
    /** The page a request is answered with when the one before it from the same browser is still running. */
    public const string BUSY_PAGE = 'signIn.secondFactor.busy';

    /** Its status: the browser's session is held by another of its requests. */
    public const int BUSY_STATUS = 409;

    /**
     * Bind the step.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(SecondFactorStep::class, SecondFactorPagesStep::class);
        $this->app->singleton(SecondFactorPagesStep::class);
        $this->app->singleton(SignInPresses::class);
    }

    /**
     * Answer a request that could not take its browser's session lock with the page that says to try again.
     */
    public function boot(): void
    {
        $this->callAfterResolving(ExceptionHandler::class, static function (ExceptionHandler $handler): void {
            if ($handler instanceof Handler) {
                $handler->dontReport(LockTimeoutException::class);
                $handler->renderable(static fn (LockTimeoutException $exception, Request $request): ?Response => $request->is('signIn', 'signIn/*', 'oauth/authorize')
                    ? new Response(view(self::BUSY_PAGE, ['errors' => new ViewErrorBag]), self::BUSY_STATUS, ['Retry-After' => '5'])
                    : null);
            }
        });
    }
}
