<?php

declare(strict_types=1);

namespace Tests\Support\SecondFactor;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Models\SecondFactor\Authenticator;
use App\Models\SecondFactor\Passkey;
use App\Models\SignIn\SignInSession;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\Api\PlainHttp;
use App\Support\Refusal;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider as AuthenticatorCodes;
use Laravel\Fortify\TwoFactorAuthenticationProvider;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\StoppedClock;

/**
 * A process of its own that does one thing of the second factor's at the same moment as others, for the
 * tests of things sent together: several of these run together against the run's database, each booting
 * the application afresh on the database's cache and sessions, as production keeps them, so what they do
 * truly meets. Started as `php -r` with the run's environment; once booted it says `ready` on a line of
 * its own and waits at the gate, a session lock the test holds, then does its one thing and prints what
 * came of it. It checks an app's codes at the time step the test drew them for, as the test's own
 * application does, so a code is not gone stale because the machine's clock moved on meanwhile.
 *
 * - `code`: checks a code from an app for a sign-in session, printing `proven` or the refusal's code.
 * - `remove`: removes one authenticator app or passkey, printing `removed`.
 * - `page`: sends one request to the sign-in pages with a browser's cookie, printing the status and,
 *   for an answer that sends the browser on, where to.
 */
final class ConcurrentSecondFactor
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $mode  `code`, `remove` or `page`.
     * @param  array<string, string|array<string, string>>  $details  What it needs, by mode.
     * @param  string  $gate  The session lock to wait at.
     * @param  int  $codesAt  The moment, in seconds, whose time step an app's codes are checked at.
     */
    public static function command(string $mode, array $details, string $gate, int $codesAt): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.var_export($mode, true).', '.var_export(json_encode($details, JSON_THROW_ON_ERROR), true).', '.var_export($gate, true).', '.$codesAt.');';
    }

    /**
     * Boot the application, wait at the gate and do the one thing.
     *
     * @param  string  $mode  What to do.
     * @param  string  $details  Its facts, as JSON.
     * @param  string  $gate  The session lock to wait at.
     * @param  int  $codesAt  The moment, in seconds, whose time step an app's codes are checked at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or something named is not there.
     */
    public static function run(string $mode, string $details, string $gate, int $codesAt): void
    {
        // The run's environment names the array store and driver; before the application is made, so
        // nothing resolved while it boots holds them.
        foreach (['MH_CACHE_STORE', 'MH_SESSION_DRIVER'] as $variable) {
            putenv($variable.'=database');
            $_ENV[$variable] = $_SERVER[$variable] = 'database';
        }
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $app->instance(AuthenticatorCodes::class, new TwoFactorAuthenticationProvider(new ClockedAppCodes(new StoppedClock(new \DateTimeImmutable('@'.$codesAt)))));
        $given = json_decode($details, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($given)) {
            throw new \RuntimeException('No facts.');
        }
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        fwrite(STDOUT, match ($mode) {
            'code' => self::code($app, $given),
            'remove' => self::remove($app, $given),
            'page' => self::page($app, $given),
            default => throw new \RuntimeException('No such thing to do.'),
        });
    }

    /**
     * Check a code from an app for a sign-in session.
     *
     * @param  Application  $app  The application.
     * @param  array<array-key, mixed>  $given  `sessionId` and `code`.
     *
     * @throws \RuntimeException When the session is not there.
     */
    private static function code(Application $app, array $given): string
    {
        $session = (new SignInSession)->newQuery()->where('public_id', $given['sessionId'] ?? '')->first() ?? throw new \RuntimeException('No such session.');
        $checked = $app->make(SecondFactorChecks::class)->checkCode($session, (string) ($given['code'] ?? ''));

        return $checked instanceof Refusal ? $checked->code->value : 'proven';
    }

    /**
     * Remove one factor.
     *
     * @param  Application  $app  The application.
     * @param  array<array-key, mixed>  $given  `authenticatorId` or `passkeyId`.
     *
     * @throws \RuntimeException When the factor is not there.
     */
    private static function remove(Application $app, array $given): string
    {
        $factors = $app->make(SecondFactorService::class);
        if (isset($given['authenticatorId'])) {
            $factors->removeAuthenticator((new Authenticator)->newQuery()->where('public_id', $given['authenticatorId'])->first() ?? throw new \RuntimeException('No such app.'));
        } else {
            $factors->removePasskey((new Passkey)->newQuery()->where('public_id', $given['passkeyId'] ?? '')->first() ?? throw new \RuntimeException('No such passkey.'));
        }

        return 'removed';
    }

    /**
     * Send one request to the sign-in pages, as the browser with the cookie.
     *
     * @param  Application  $app  The application.
     * @param  array<array-key, mixed>  $given  `method`, `path`, `form`, `cookieName`, `cookie` and `address`.
     */
    private static function page(Application $app, array $given): string
    {
        $form = is_array($given['form'] ?? null) ? $given['form'] : [];
        $request = Request::create(
            rtrim((string) $app->make('config')->get('app.url'), '/').(string) ($given['path'] ?? ''),
            (string) ($given['method'] ?? 'GET'),
            $form,
            [(string) ($given['cookieName'] ?? '') => (string) ($given['cookie'] ?? '')],
            [],
            ['MH_LISTENER' => PlainHttp::DIRECT_LISTENER, 'REMOTE_ADDR' => (string) ($given['address'] ?? ''), 'HTTP_ACCEPT' => 'text/html', 'HTTP_SEC_FETCH_SITE' => 'same-origin'],
        );
        $response = $app->make(HttpKernel::class)->handle($request);
        $location = $response->headers->get('Location');

        return $response->getStatusCode().($location === null ? '' : ' '.(string) parse_url($location, PHP_URL_PATH));
    }
}
