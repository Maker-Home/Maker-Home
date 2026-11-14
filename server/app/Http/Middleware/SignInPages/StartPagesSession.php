<?php

declare(strict_types=1);

namespace App\Http\Middleware\SignInPages;

use App\Support\FirstParty\FirstPartyCall;
use App\Support\System\ShutdownSteps;
use Closure;
use Illuminate\Cache\Lock as CacheLock;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laravel's session for the sign-in pages (docs/design.md SEC-32, LOG-3), but for one thing: the address
 * of a page opened is kept in the session, as Laravel keeps every GET's to send a browser back, except
 * the address that opens a link, which carries its secret. That page sends the browser on at once, so
 * nothing would ever replace it, and a secret would sit in the session's row.
 *
 * It is handed the cache, as Laravel hands its own, since its lock on the browser's session is taken there
 * (config/session.php). While a request holds that lock, a step in {@see ShutdownSteps} lets it go, so a
 * request PHP stops at its time limit frees its browser at once, where Laravel's own release is never
 * reached and the browser would wait out the lock's whole time (R128, SEC-48). A request the web server
 * ends from outside is still covered by the lock's own time.
 *
 * A session opened through a frontend's key ({@see FirstPartyCall::openedThroughAKey()}) is unknown here:
 * its cookie is answered as one the pages never gave, with a new, empty session under a new id, and the
 * session it named is left as it was. So a handle read on a frontend's host is of no use at the pages or
 * at the authorization address, which starts its session here too (API-16, SEC-21).
 */
final class StartPagesSession extends StartSession
{
    /** The path whose query string carries a link's secret. */
    private const string LINKS_PATH = 'signIn/links';

    /**
     * @param  SessionManager  $manager  Laravel's sessions.
     * @param  CacheFactory  $cache  The cache the lock on a browser's session is taken in.
     * @param  ShutdownSteps  $shutdown  Lets the lock go when the process ends while it is held.
     */
    public function __construct(SessionManager $manager, CacheFactory $cache, private readonly ShutdownSteps $shutdown)
    {
        parent::__construct($manager, static fn (): CacheFactory => $cache);
    }

    /**
     * Laravel's handling of a request under the lock on its browser's session, with the lock also let go
     * when the process ends while it is held.
     *
     * @param  Request  $request  The request.
     * @param  Session  $session  The browser's session; Laravel declares it with no type.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     * @return ?Response Null only for a request with no route, as Laravel answers it.
     *
     * @throws \LogicException When the store the lock is taken in keeps no locks, which every configured one does.
     */
    #[\Override]
    protected function handleRequestWhileBlocking(Request $request, mixed $session, Closure $next): ?Response
    {
        $route = $request->route();
        if (! $route instanceof Route) {
            return null;
        }
        $store = $this->cache($this->manager->blockDriver())->getStore();
        if (! $store instanceof LockProvider) {
            throw new \LogicException('The store a browser\'s session is locked in keeps locks (config/session.php).');
        }
        $lock = $store->lock('session:'.$session->getId(), $route->locksFor() ?: $this->manager->defaultRouteBlockLockSeconds());
        if ($lock instanceof CacheLock) {
            $lock->betweenBlockedAttemptsSleepFor(50);
        }
        $step = null;
        try {
            $lock->block($route->waitsFor() ?? $this->manager->defaultRouteBlockWaitSeconds());
            $step = $this->shutdown->add(static function () use ($lock): void {
                $lock->release();
            });

            return $this->handleStatefulRequest($request, $session, $next);
        } finally {
            $lock->release();
            if ($step !== null) {
                $this->shutdown->forget($step);
            }
        }
    }

    /**
     * Laravel's start of the browser's session, but for a session opened through a frontend's key, which
     * is replaced by a new one and never adopted.
     *
     * @param  Request  $request  The request.
     * @param  Session  $session  The browser's session; Laravel declares it with no type.
     */
    #[\Override]
    protected function startSession(Request $request, mixed $session): Session
    {
        $started = parent::startSession($request, $session);
        if (FirstPartyCall::openedThroughAKey($started)) {
            $started->flush();
            $started->migrate();
            $started->regenerateToken();
        }

        return $started;
    }

    /**
     * Keep the page's address, unless it carries a link's secret.
     *
     * @param  Request  $request  The request.
     * @param  Session  $session  The browser's session; Laravel declares it with no type.
     */
    #[\Override]
    protected function storeCurrentUrl(Request $request, mixed $session): void
    {
        if (! $request->is(self::LINKS_PATH)) {
            parent::storeCurrentUrl($request, $session);
        }
    }
}
