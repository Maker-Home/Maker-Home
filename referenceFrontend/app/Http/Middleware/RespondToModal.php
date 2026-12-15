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
 * The answer to a form sent from a modal (public/assets/modal.js), or sent in place by the script that
 * redraws the parts of a page (public/assets/parts.js), read from what the controller left, so no
 * controller knows a modal or a part exists. A form's page is shown in a modal over the page it was
 * opened from; the script sends the form with the header {@see HEADER}, and reads the answer by its
 * status alone. A form that names the parts of its page its answer redraws is sent with the header
 * {@see TARGET_HEADER} instead, and is answered the same way. For such a request answered with a
 * redirect:
 *
 * - where a refusal for the form was kept in this request for the next page (AdminFeedback::REFUSAL, the
 *   one place a refusal is kept), the redirect stands: the script follows it to the form's own page,
 *   drawn again with the server's words and what was typed put back, and shows that page in the modal;
 *   and so it does where the form was sent back to add or remove a row (AdminFeedback::SENT_BACK);
 * - anything else, a saved form, a form that asks a reauthentication (whose dialog was kept for the page
 *   under the modal, and which keeps no refusal), a sign-in that ran out, becomes `204` with the address
 *   in {@see GO_HEADER}: the script closes the modal and the browser goes there, so the page drawn next
 *   is the server's own, with its sentence or its dialog, and there are never two dialogs at once. Where
 *   the modal holds a page that draws its own answers (a session's panel) and the address is that page,
 *   the script reads it into the modal instead, so the answer is drawn where the press was made.
 *
 * A page the script that redraws parts reads for itself, a GET with {@see TARGET_HEADER}, that draws the
 * dialog that confirms it is you (or the one that leads to setting up a second factor) is a page the
 * script cannot draw in place, so it goes there: what was flashed for this page (the dialog that leads
 * to the set-up, the sentence that something was done) is kept for that next load, and not used up by
 * the script's read.
 *
 * Every other answer passes as it came: a page drawn (the forgery check, a limit, a fault) is shown by
 * the script in the modal with Close. The headers the answer carried (its cookies, its Cache-Control) are kept. It
 * stands innermost in the web group, inside the session, so it reads the flash before the session is
 * written.
 */
final readonly class RespondToModal
{
    /** The header the script sends a form from a modal with. */
    public const string HEADER = 'MH-Modal';

    /** The header the script that redraws a page's parts sends a form with; its value names the parts. */
    public const string TARGET_HEADER = 'MH-Target';

    /** The header of a `204` that names where the browser goes next. */
    public const string GO_HEADER = 'MH-Go';

    /** The dialog that confirms it is you, as a page draws it (<x-confirm-dialog>). */
    private const string DIALOG = '/<dialog\b[^>]*\sdata-mh-confirm[\s>]/';

    /**
     * Turn a redirect into the script's answer where the request came from a modal or was sent in place.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($request->isMethod('GET') && $request->headers->has(self::TARGET_HEADER) && $request->hasSession() && self::drawsTheDialog($response)) {
            self::keepFlash($request->session());

            return $response;
        }
        if (! ($request->headers->has(self::HEADER) || $request->headers->has(self::TARGET_HEADER)) || ! $response->isRedirect()) {
            return $response;
        }
        if ($request->hasSession() && (self::flashedNow($request->session(), AdminFeedback::REFUSAL) || self::flashedNow($request->session(), AdminFeedback::SENT_BACK))) {
            return $response;
        }
        $answer = new PageResponse('', 204);
        $answer->headers = clone $response->headers;
        $answer->headers->remove('Location');
        $answer->headers->set(self::GO_HEADER, (string) $response->headers->get('Location'));

        return $answer;
    }

    /**
     * Whether a page draws the dialog that confirms it is you.
     *
     * @param  Response  $response  The page.
     */
    private static function drawsTheDialog(Response $response): bool
    {
        return preg_match(self::DIALOG, (string) $response->getContent()) === 1;
    }

    /**
     * Keep everything this request read from the flash for the next request, as Laravel's own reflash
     * does.
     *
     * @param  Session  $session  The browser's session.
     */
    private static function keepFlash(Session $session): void
    {
        $old = $session->get('_flash.old');
        $new = $session->get('_flash.new');
        $session->put('_flash.new', array_values(array_unique([...(is_array($new) ? $new : []), ...(is_array($old) ? $old : [])])));
        $session->put('_flash.old', []);
    }

    /**
     * Whether this request kept something for the next page, a refusal or a form sent back: flashed now,
     * and not what an earlier request left that this one only reads.
     *
     * @param  Session  $session  The browser's session.
     * @param  string  $key  The session key (AdminFeedback::REFUSAL, AdminFeedback::SENT_BACK).
     */
    private static function flashedNow(Session $session, string $key): bool
    {
        $flashed = $session->get('_flash.new');

        return is_array($flashed) && in_array($key, $flashed, true);
    }
}
