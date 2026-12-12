<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Admin\ConfirmResponses;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\ConfirmOutcome;
use App\Support\Admin\PendingReauthentication;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The answer of the dialog that confirms it is you, at the kept form's own address (docs/design.md
 * SEC-59, SEC-21, D200): a sending that names a state is the dialog's answer, which is given here before
 * any screen reads the request ({@see Reauthentications::answer()}). Once it is given, the fields the person
 * typed are put back from where they are kept on the frontend's own server, in place of everything the
 * answer carried, and the screen's controller
 * sends the form, so the action goes through on the one press of Confirm. The way and the answer are
 * taken off the request first, so no screen sees them. A second press is answered that it was sent, a
 * state nothing waits under that nothing waits, a wrong answer draws the dialog again, and a sending that
 * names no state passes as it came. The answer for a page that only reads goes to `/confirm`, whose
 * controller gives it the same way. It stands in the web group after the forgery check. On every
 * request through the browser's session it first drops what has run out of the forms kept, this
 * browser's and every other's ({@see Reauthentications::prune()}).
 */
final readonly class ConfirmAndResume
{
    /** The route name of the address a page's answer goes to, which answers it itself. */
    private const string PAGE_ANSWER_ROUTE = 'confirm.give';

    /**
     * @param  Reauthentications  $reauthentications  The forms that wait for the dialog.
     * @param  ConfirmResponses  $responses  The pages for an answer not given.
     */
    public function __construct(
        private Reauthentications $reauthentications,
        private ConfirmResponses $responses,
    ) {}

    /**
     * Give the dialog's answer, and put the kept fields back once it is given.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->hasSession()) {
            $this->reauthentications->prune();
        }
        if ($request->isMethod('GET') || ! $request->request->has(Reauthentications::STATE_FIELD) || $request->routeIs(self::PAGE_ANSWER_ROUTE)) {
            return $next($request);
        }
        $state = $request->request->get(Reauthentications::STATE_FIELD);
        $outcome = $this->reauthentications->answer(is_string($state) ? $state : '', $request);

        if ($outcome instanceof ConfirmOutcome) {
            return $this->responses->to($outcome);
        }

        return $outcome instanceof PendingReauthentication ? $next($request) : $outcome;
    }
}
