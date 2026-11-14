<?php

declare(strict_types=1);

namespace App\Http\Middleware\SignInPages;

use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;

/**
 * Laravel's session for the sign-in pages (docs/design.md SEC-32, LOG-3), but for one thing: the address
 * of a page opened is kept in the session, as Laravel keeps every GET's to send a browser back, except
 * the address that opens a link, which carries its secret. That page sends the browser on at once, so
 * nothing would ever replace it, and a secret would sit in the session's row.
 */
final class StartPagesSession extends StartSession
{
    /** The path under which a link's secret travels. */
    private const string LINKS_PATH = 'signIn/links/*';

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
