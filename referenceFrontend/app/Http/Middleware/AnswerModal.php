<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Admin\AdminFeedback;
use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Http\Response as PageResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The answer to a form sent from a modal (public/assets/modal.js), read from what the controller left,
 * so no controller knows a modal exists. A form's page is shown in a modal over the page it was opened
 * from; the script sends the form with the header {@see HEADER}, and reads the answer by its status
 * alone. For such a request answered with a redirect:
 *
 * - where a refusal for the form was kept in this request for the next page (AdminFeedback::REFUSAL, the
 *   one place a refusal is kept), the redirect stands: the script follows it to the form's own page,
 *   drawn again with the server's words and what was typed put back, and shows that page in the modal;
 * - anything else, a saved form, a form that asks a reauthentication (whose dialog was kept for the page
 *   under the modal, and which keeps no refusal), a sign-in that ran out, becomes `204` with the address
 *   in {@see GO_HEADER}: the script closes the modal and the browser goes there, so the page drawn next
 *   is the server's own, with its sentence or its dialog, and there are never two dialogs at once. Where
 *   the modal holds a page that draws its own answers (an event's panel) and the address is that page,
 *   the script reads it into the modal instead, so the answer is drawn where the press was made.
 *
 * Every other answer passes as it came: a page drawn (the forgery check, a limit, a fault) is shown by
 * the script in the modal with Close. The headers the answer carried (its cookies, no-store) are kept. It
 * stands innermost in the web group, inside the session, so it reads the flash before the session is
 * written.
 */
final readonly class AnswerModal
{
    /** The header the script sends a form from a modal with. */
    public const string HEADER = 'MH-Modal';

    /** The header of a `204` that names where the browser goes next. */
    public const string GO_HEADER = 'MH-Go';

    /**
     * Turn a redirect into the modal's answer where the request came from a modal.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $request->headers->has(self::HEADER) || ! $response->isRedirect()) {
            return $response;
        }
        if ($request->hasSession() && self::refusalKept($request->session())) {
            return $response;
        }
        $answer = new PageResponse('', 204);
        $answer->headers = clone $response->headers;
        $answer->headers->remove('Location');
        $answer->headers->set(self::GO_HEADER, (string) $response->headers->get('Location'));

        return $answer;
    }

    /**
     * Whether this request kept a refusal for the next page: flashed now, and not one an earlier
     * request left that this one only reads.
     *
     * @param  Session  $session  The browser's session.
     */
    private static function refusalKept(Session $session): bool
    {
        $flashed = $session->get('_flash.new');

        return is_array($flashed) && in_array(AdminFeedback::REFUSAL, $flashed, true);
    }
}
