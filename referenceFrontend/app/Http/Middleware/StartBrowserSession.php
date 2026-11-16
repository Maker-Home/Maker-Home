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
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;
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
 * person typed or started, which {@see MarkNoStore} reads to mark the answer not to be stored.
 *
 * The answer to a request on a session a reauthentication left behind, which holds only the mark that a
 * press was sent (App\Services\Admin\Reauthentications), sets no cookie: the browser keeps the new session
 * the reauthentication gave it, which the first press's answer named.
 */
final class StartBrowserSession extends StartSession
{
    /** The session's key for the fields a form is drawn again with, as Laravel names it. */
    private const string OLD_INPUT = '_old_input';

    /**
     * @param  SessionManager  $manager  The session manager.
     * @param  CacheFactory  $cache  The cache, whose store holds the locks on browsers' sessions.
     * @param  Repository  $context  Laravel's context, where it notes for {@see MarkNoStore} that the session held what a person typed or started.
     */
    public function __construct(SessionManager $manager, CacheFactory $cache, private readonly Repository $context)
    {
        parent::__construct($manager, static fn (): CacheFactory => $cache);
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
     * Write the session, with every sign-in secret taken out of the fields flashed for a form.
     *
     * @param  Request  $request  The request.
     */
    #[\Override]
    protected function saveSession(mixed $request): void
    {
        $session = $this->manager->driver();
        if (MarkNoStore::holdsPersonal($session)) {
            $this->context->addHidden(MarkNoStore::HELD_PERSONAL, true);
        }
        $flashed = $session->get(self::OLD_INPUT);
        if (is_array($flashed)) {
            $session->put(self::OLD_INPUT, SecretFields::without($flashed));
        }
        parent::saveSession($request);
    }
}
