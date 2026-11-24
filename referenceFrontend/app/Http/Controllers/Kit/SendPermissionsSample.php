<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /components/permissions`: the sample form of the kit's page of the permissions sent
 * (ShowPermissionParts). It keeps, for the next page alone, the list of permissions it was sent, as a
 * role's form sends them, one key a value, and sends the browser back to the page, which shows the list.
 * It keeps nothing else and calls no API. It is served where the component page is, and nowhere else
 * (routes/web/kit.php).
 */
final readonly class SendPermissionsSample
{
    /** The session's key for the list sent, kept for the next page alone. */
    public const string SENT = 'kitPermissionsSent';

    /**
     * @param  Session  $session  The browser's session.
     * @param  UrlGenerator  $urls  The kit's page.
     */
    public function __construct(private Session $session, private UrlGenerator $urls) {}

    /**
     * Keep the list sent and go back to the page.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $sent = $request->input(ShowPermissionParts::FIELD);
        $this->session->flash(self::SENT, array_values(array_filter(is_array($sent) ? $sent : [], is_string(...))));

        return new RedirectResponse($this->urls->route('kit.permissions'), 303);
    }
}
