<?php

declare(strict_types=1);

namespace Tests\Support\RateLimits;

use App\Contracts\RateLimits\FailureLimit;
use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Contracts\RateLimits\UnknownCodeLimit;
use App\Enums\Catalogue\RateLimitClass;
use App\Services\RateLimits\SourceLimiter;
use App\Services\SignIn\TokenAddressLimiter;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\RateLimiter as RateLimiterFacade;
use League\OAuth2\Server\AuthorizationServer;

/**
 * Puts the limits' counts in one cache store for a test: the database, as the server counts them, where
 * a count written inside a transaction that rolls back is undone with it, or the array store the test
 * runs use, which no rollback reaches. A count made in the right place holds the same in both. What
 * holds a limiter (the token address's server among them) is made again.
 */
final class LimiterStore
{
    /**
     * Count in the named store from here on, keeping the classes' named limiters.
     *
     * @param  Application  $app  The test's application.
     * @param  string  $store  The cache store: `database` or `array`.
     */
    public static function use(Application $app, string $store): void
    {
        $app->make('config')->set(['cache.default' => $store, 'cache.limiter' => $store]);
        $before = $app->make(RateLimiter::class);
        $limiter = new RateLimiter($app->make('cache')->store($store));
        foreach (RateLimitClass::cases() as $class) {
            $named = $before->limiter($class->value);
            if ($named !== null) {
                $limiter->for($class->value, $named);
            }
        }
        $app->instance(RateLimiter::class, $limiter);
        RateLimiterFacade::clearResolvedInstance(RateLimiter::class);
        foreach ([SourceLimiter::class, FailureLimit::class, RefusedCredentialLimit::class, UnknownCodeLimit::class, TokenAddressLimiter::class, AuthorizationServer::class] as $made) {
            $app->forgetInstance($made);
        }
    }
}
