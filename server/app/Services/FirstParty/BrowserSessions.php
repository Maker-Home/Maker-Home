<?php

declare(strict_types=1);

namespace App\Services\FirstParty;

use App\Support\Api\RefusalResponse;
use App\Support\FirstParty\BrowserSessionRows;
use App\Support\FirstParty\FirstPartyCall;
use App\Support\FirstParty\FirstPartyRefusals;
use App\Support\PublicId;
use App\Support\System\ShutdownSteps;
use Closure;
use Illuminate\Cache\Lock as CacheLock;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Session\SessionManager;
use Symfony\Component\HttpFoundation\Response;

/**
 * The session of the browser a first-party call is made for (docs/design.md API-16, SEC-21, R128): a
 * session of the session manager's default store, the store the sign-in pages run on, started from the
 * handle stated in `MH-Browser-Session` alone and reached by `$request->session()`, so the services of
 * the sign-in part and the `signIn` guard find it with no change. No cookie is read and none is set: the
 * answer carries the handle to keep in the same header. The row the database store keeps names no person
 * and no address ({@see BrowserSessionRows}).
 *
 * A session knows the key it was opened through: its public id is kept in the session under
 * {@see FirstPartyCall::OPENED_THROUGH}. A handle stated under another key, a handle the store holds no
 * row for, and a session born at the server's pages are unknown alike, and unknown is never adopted: a
 * new session is started under a new handle, and the fingerprint of the handle as it was stated is kept on
 * the request ({@see FirstPartyCall::PRESSED_AS_ATTRIBUTE}). Opening a new session is counted against the
 * key ({@see KeyBrowserLimit}), before it is opened.
 *
 * One browser's calls are answered one at a time, as its pages are: the call holds the lock the pages
 * hold, on the handle as stated, in the cache store the session configuration names, from before the
 * session is read until after it is written. A call that cannot get it in the configured wait is answered
 * `unavailable` with the seconds to wait, and nothing is read. While the lock is held, a step in
 * {@see ShutdownSteps} lets it go, so a request PHP stops at its time limit frees its browser at once.
 */
final readonly class BrowserSessions
{
    /**
     * @param  SessionManager  $manager  Laravel's sessions, whose default store is the browser's.
     * @param  CacheFactory  $cache  The cache the lock on a browser's session is taken in.
     * @param  ShutdownSteps  $shutdown  Lets the lock go when the process ends while it is held.
     * @param  KeyBrowserLimit  $limit  Counts a session opened through a key.
     */
    public function __construct(
        private SessionManager $manager,
        private CacheFactory $cache,
        private ShutdownSteps $shutdown,
        private KeyBrowserLimit $limit,
    ) {}

    /**
     * Run a call on the browser's session its handle names, or on a new one, and answer the handle.
     *
     * @param  Request  $request  The call, past the first-party step's checks.
     * @param  PublicId  $integrationKeyId  The key the call came through.
     * @param  Closure(Request): Response  $next  The rest of the call, run with the session started.
     *
     * @throws \LogicException When the store the lock is taken in keeps no locks, which every configured one does.
     */
    public function run(Request $request, PublicId $integrationKeyId, Closure $next): Response
    {
        $stated = $request->headers->get(FirstPartyCall::HANDLE_HEADER);
        $session = $this->manager->driver();
        $handler = $session->getHandler();
        if ($handler instanceof DatabaseSessionHandler && ! $handler instanceof BrowserSessionRows) {
            $session->setHandler(BrowserSessionRows::of($handler));
        }
        // A value of another form than a handle's names no session: a new one is started.
        $session->setId(FirstPartyCall::isHandle($stated) ? $stated : null);
        $lockStore = $this->cache->store($this->manager->blockDriver())->getStore();
        if (! $lockStore instanceof LockProvider) {
            throw new \LogicException('The store a browser\'s session is locked in keeps locks (config/session.php).');
        }
        $lock = $lockStore->lock('session:'.$session->getId(), $this->manager->defaultRouteBlockLockSeconds());
        if ($lock instanceof CacheLock) {
            $lock->betweenBlockedAttemptsSleepFor(50);
        }
        $wait = $this->manager->defaultRouteBlockWaitSeconds();
        try {
            $lock->block($wait);
        } catch (LockTimeoutException) {
            return new RefusalResponse(FirstPartyRefusals::browserBusy(), ['Retry-After' => (string) max(1, $wait)]);
        }
        $step = $this->shutdown->add(static function () use ($lock): void {
            $lock->release();
        });
        try {
            $session->start();
            if ($session->get(FirstPartyCall::OPENED_THROUGH) !== $integrationKeyId->value) {
                $refused = $this->limit->open($integrationKeyId);
                if ($refused !== null) {
                    return $refused;
                }
                if (is_string($stated) && $stated !== '') {
                    $request->attributes->set(FirstPartyCall::PRESSED_AS_ATTRIBUTE, hash('sha256', $stated));
                }
                $session->flush();
                $session->migrate();
                $session->regenerateToken();
                $session->put(FirstPartyCall::OPENED_THROUGH, $integrationKeyId->value);
            }
            $request->setLaravelSession($session);
            $response = $next($request);
            // A step that started the session afresh, as signing out does, emptied it: it is still this key's.
            $session->put(FirstPartyCall::OPENED_THROUGH, $integrationKeyId->value);
            $session->save();
            $response->headers->set(FirstPartyCall::HANDLE_HEADER, $session->getId());

            return $response;
        } finally {
            $lock->release();
            $this->shutdown->forget($step);
        }
    }
}
