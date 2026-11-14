<?php

declare(strict_types=1);

namespace App\Http\Middleware\SignInPages;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;

/**
 * Laravel's session for the sign-in pages (docs/design.md SEC-32, LOG-3), but for one thing: the address
 * of a page opened is kept in the session, as Laravel keeps every GET's to send a browser back, except
 * the address that opens a link, which carries its secret. That page sends the browser on at once, so
 * nothing would ever replace it, and a secret would sit in the session's row.
 *
 * It is handed the cache, as Laravel hands its own, since its lock on the browser's session is taken there
 * (config/session.php).
 */
final class StartPagesSession extends StartSession
{
    /** The path whose query string carries a link's secret. */
    private const string LINKS_PATH = 'signIn/links';

    /**
     * @param  SessionManager  $manager  Laravel's sessions.
     * @param  CacheFactory  $cache  The cache the lock on a browser's session is taken in.
     */
    public function __construct(SessionManager $manager, CacheFactory $cache)
    {
        parent::__construct($manager, static fn (): CacheFactory => $cache);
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
