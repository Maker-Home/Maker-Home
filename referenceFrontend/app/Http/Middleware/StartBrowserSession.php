<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Admin\Reauthentications;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SecretFields;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository;
use Illuminate\Routing\Route;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Session\Store;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laravel's session step, with the lock on one browser's session as config/session.php sets it, and
 * two things kept out of the session's entry (docs/design.md LOG-3, SEC-18, D199).
 *
 * The address of a link's landing page is never kept as the previous address, since its query carries
 * the link's secret once ({@see SecretFields::inAddress()}); the previous address stays what it was.
 * And a field that carries a sign-in secret is taken out of the fields flashed for a form drawn again,
 * whoever flashed them, just before the session is written, so no controller's slip keeps one. Before it
 * is written, and so before a form's old input is let go, it notes whether the session held what a
 * person typed or started, which {@see MarkCacheControl} reads to mark the answer as that person's alone.
 *
 * The answer to a request on a session a reauthentication left behind, which holds only the mark that a
 * press was sent (App\Services\Admin\Reauthentications), sets no cookie: the browser keeps the new session
 * the reauthentication gave it, which the first press's answer named.
 *
 * A quiet read, a GET a part of a page sends to read itself again (the header {@see QUIET_READ_HEADER},
 * public/assets/parts.js), uses up nothing that was flashed and is not written when it ends. So a read
 * under way when a press is made never takes the press's done line or refusal from the page the press
 * reads next, and never writes its own copy of the session over what another request wrote: the lock
 * on the browser's session (config/session.php) has the requests take turns, and a quiet read is read
 * from the store after the request before it was written and writes nothing back. The header is heeded
 * only where a part can be reading: on a page that asks for a sign-in (the middleware
 * {@see RequireSignIn::ALIAS}), and on the kit's pages (routes named `kit.`, served in development and
 * testing alone), but never on a page that takes a sign-in secret or that a link lands on
 * ({@see SecretFields::inRequest()}: signing in and its finish, the dialog that confirms it is you, the
 * security pages, a link's landing). Every other request that carries it is answered as any request is.
 * The session's life is the time since it was last written. A quiet read by itself does not make it
 * longer, and does not end it; page loads and presses keep it alive as before. What must be kept the
 * moment it happens is written at once, by whichever request it happens in
 * ({@see SessionSignInStore::writeNow()}: a renewal of the token, a renewal that went unanswered, a
 * sign-in, a new session id), and that write does make the session's life longer. A quiet read never
 * renews the token and starts nothing: one that can no longer read is answered as stopped
 * (App\Support\QuietReadStop). For a quiet read what was flashed is put back for the next request
 * first, so a write made at once keeps it too. Its answer names the session in its cookie as any answer
 * does.
 */
final class StartBrowserSession extends StartSession
{
    /** The header of a quiet read, which a part of a page sends to read itself again. */
    public const string QUIET_READ_HEADER = 'MH-Read-Again';

    /** The start of the names of the kit's routes, served in development and testing alone (routes/web/kit.php). */
    private const string KIT_ROUTES = 'kit.';

    /** The session's key for the fields a form is drawn again with, as Laravel names it. */
    private const string OLD_INPUT = '_old_input';

    /**
     * @param  SessionManager  $manager  The session manager.
     * @param  CacheFactory  $cache  The cache, whose store holds the locks on browsers' sessions.
     * @param  Repository  $context  Laravel's context, where it notes for {@see MarkCacheControl} that the session held what a person typed or started.
     */
    public function __construct(SessionManager $manager, CacheFactory $cache, private readonly Repository $context)
    {
        parent::__construct($manager, static fn (): CacheFactory => $cache);
    }

    /**
     * Start the session, and for a quiet read put back what was flashed for this request, so it is still
     * there for the next one whatever is written meanwhile.
     *
     * @param  Request  $request  The request.
     * @param  Session  $session  The request's session.
     */
    #[\Override]
    protected function startSession(Request $request, mixed $session): Session
    {
        $started = parent::startSession($request, $session);
        if (self::isQuietRead($request) && $started instanceof Store) {
            $started->reflash();
        }

        return $started;
    }

    /**
     * Whether a request is a quiet read: a GET that carries {@see QUIET_READ_HEADER}, of a page where a
     * part can be reading (one that asks for a sign-in, or the kit's) and that takes no sign-in secret
     * and is no link's landing.
     *
     * @param  Request  $request  The request.
     */
    public static function isQuietRead(Request $request): bool
    {
        $route = $request->route();
        if (! $request->isMethod('GET') || ! $request->headers->has(self::QUIET_READ_HEADER) || ! $route instanceof Route || SecretFields::inRequest($request)) {
            return false;
        }

        return in_array(RequireSignIn::ALIAS, $route->gatherMiddleware(), true) || str_starts_with((string) $route->getName(), self::KIT_ROUTES);
    }

    /**
     * Keep the request's address as the previous one, unless it carries a link's secret.
     *
     * @param  Request  $request  The request.
     * @param  Session  $session  The request's session.
     */
    #[\Override]
    protected function storeCurrentUrl(Request $request, mixed $session): void
    {
        if (SecretFields::inAddress($request)) {
            return;
        }
        parent::storeCurrentUrl($request, $session);
    }

    /**
     * Name the session in the answer's cookie, unless it is one a reauthentication left behind and nobody has
     * signed in to since.
     *
     * @param  Response  $response  The answer.
     * @param  Session  $session  The request's session.
     */
    #[\Override]
    protected function addCookieToResponse(Response $response, Session $session): void
    {
        if ($session->get(Reauthentications::LEFT_BEHIND_KEY) === true && ! $session->has(SessionSignInStore::GRANT)) {
            return;
        }
        parent::addCookieToResponse($response, $session);
    }

    /**
     * Write the session, with every sign-in secret taken out of the fields flashed for a form; a quiet
     * read's is not written.
     *
     * @param  Request  $request  The request.
     */
    #[\Override]
    protected function saveSession(mixed $request): void
    {
        $session = $this->manager->driver();
        if (MarkCacheControl::holdsPersonal($session)) {
            $this->context->addHidden(MarkCacheControl::HELD_PERSONAL, true);
        }
        if (self::isQuietRead($request)) {
            return;
        }
        $flashed = $session->get(self::OLD_INPUT);
        if (is_array($flashed)) {
            $session->put(self::OLD_INPUT, SecretFields::without($flashed));
        }
        parent::saveSession($request);
    }
}
