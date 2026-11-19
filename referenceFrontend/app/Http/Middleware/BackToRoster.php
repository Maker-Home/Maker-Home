<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Admin\RefererPage;
use Closure;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A press on a roster comes back to the address of the roster it was pressed on (docs/codingStandards.md,
 * Pages: a press acts in place). One roster is drawn at two addresses: the event's own (the route this
 * middleware is given), which shows the meeting of today, or else the next, or else the last, and a
 * meeting's under it (`…/meetings/{meetingId}`). A press names its meeting, so its controller sends the
 * browser back to that meeting's address, and a press that names none (Withdraw of a request) to the
 * event's own. Where the press was sent from the other address of the same roster, as the request's
 * Referer from this frontend says, the redirect goes there instead: from the event's own address to it,
 * and from a meeting's to that meeting's. So the page a press is answered with is the page it was made
 * on, which public/assets/parts.js redraws in place, and the address in the browser does not change
 * under the person. A redirect from one meeting's address to another's, or to any other page, and every
 * answer that is not a redirect, pass as they came. The Referer is read by the one rule
 * ({@see RefererPage}), and this roster's pages are the event's own and every meeting's under it.
 */
final readonly class BackToRoster
{
    /** A meeting's address under the event's own, after the event's path. */
    private const string MEETING = '/meetings/[A-Za-z0-9]{22,64}';

    /**
     * @param  UrlGenerator  $urls  The event's own address.
     */
    public function __construct(
        private UrlGenerator $urls,
    ) {}

    /**
     * Send the press back to the roster's address it came from.
     *
     * @param  Request  $request  The press.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     * @param  string  $roster  The name of the route of the event's own roster, which takes `eventId`.
     */
    public function handle(Request $request, Closure $next, string $roster): Response
    {
        $response = $next($request);
        $eventId = $request->route('eventId');
        if (! $response instanceof RedirectResponse || $request->isMethod('GET') || ! is_string($eventId)) {
            return $response;
        }
        $whole = $this->urls->route($roster, ['eventId' => $eventId], false);
        $to = RefererPage::pathOf($request, $response->getTargetUrl());
        $from = RefererPage::path($request);
        if ($to === null || $from === null || $to === $from || ! self::draws($whole, $to) || ! self::draws($whole, $from) || ($to !== $whole && $from !== $whole)) {
            return $response;
        }
        $response->setTargetUrl($request->getSchemeAndHttpHost().$from);

        return $response;
    }

    /**
     * Whether a path draws the roster: the event's own, or a meeting's under it.
     *
     * @param  string  $whole  The path of the event's own roster.
     * @param  string  $path  The path.
     */
    private static function draws(string $whole, string $path): bool
    {
        return $path === $whole || preg_match('#^'.preg_quote($whole, '#').self::MEETING.'$#', $path) === 1;
    }
}
