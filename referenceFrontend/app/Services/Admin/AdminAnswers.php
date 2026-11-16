<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * How an admin screen answers the browser after it has called the API (docs/design.md API-3, SEC-59).
 *
 * A page whose operation was refused shows the refusal in the API's own words, in the admin layout,
 * under a status that fits it. An action that was refused goes back to its form with the refusal and
 * the fields as they were typed, so each field at fault is marked on its field; an action that needs a
 * reauthentication or the second factor again goes back to its page with the dialog that confirms it is you
 * ({@see Reauthentications::roundTrip()}). An action that was done goes on to the page it names, with a
 * sentence that says so. What is shown once, a secret the API made, is never handed through here: a
 * screen draws it in the answer to the action itself.
 */
final readonly class AdminAnswers
{
    /**
     * @param  Factory  $views  Blade.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what a person sees.
     * @param  Reauthentications  $reauthentications  The dialog that confirms it is you.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  AdminFeedback  $feedback  Where the sentence or the refusal is kept for the next page.
     */
    public function __construct(
        private Factory $views,
        private RefusalsForPeople $refusals,
        private Reauthentications $reauthentications,
        private Redirector $redirect,
        private AdminFeedback $feedback,
    ) {}

    /**
     * A page whose operation was refused.
     *
     * @param  Refusal  $refusal  The API's refusal.
     * @param  string  $operationId  The operation that refused, for the log.
     * @param  string  $title  The page's title.
     */
    public function refusedPage(Refusal $refusal, string $operationId, string $title): Response
    {
        return $this->shownRefusedPage($this->refusals->forPerson($refusal, $operationId), $title);
    }

    /**
     * A page drawn with a refusal already fit to show: the one refused page of the admin screens.
     *
     * @param  ShownRefusal  $refusal  The refusal, as a person may see it.
     * @param  string  $title  The page's title.
     */
    public function shownRefusedPage(ShownRefusal $refusal, string $title): Response
    {
        return new Response($this->views->make('admin.refused', ['title' => $title, 'refusal' => $refusal])->render(), self::statusOf($refusal));
    }

    /**
     * An action that was refused: back to its page with the dialog when the API asks for a reauthentication
     * or the second factor again, and otherwise back to the form with the refusal.
     *
     * @param  Refusal  $refusal  The API's refusal.
     * @param  string  $operationId  The operation that refused.
     * @param  array<string, string>  $pathParameters  Its path parameters, by name, which a reauthentication names.
     * @param  Request  $request  The form the person sent.
     */
    public function actionRefused(Refusal $refusal, string $operationId, array $pathParameters, Request $request): RedirectResponse
    {
        $next = $this->reauthentications->roundTrip($this->refusals->forPerson($refusal, $operationId), $operationId, $pathParameters, $request);

        return $next instanceof RedirectResponse ? $next : $this->back($next, $request);
    }

    /**
     * Back to the form the request came from, with a refusal and the fields as they were typed: for a
     * form sent once its dialog was answered, the page it was first sent from.
     *
     * @param  ShownRefusal  $refusal  What to show.
     * @param  Request  $request  The form the person sent.
     */
    public function back(ShownRefusal $refusal, Request $request): RedirectResponse
    {
        $input = $request->request->all();
        unset($input['_token'], $input['_method']);
        $from = Reauthentications::resumedFrom($request);

        $this->feedback->refused($refusal);

        return ($from === null ? $this->redirect->back() : $this->redirect->to($from))->withInput($input);
    }

    /**
     * On to a page once an action was done, with the sentence that says so.
     *
     * @param  string  $address  The page.
     * @param  string  $sentence  What was done, for the person.
     */
    public function done(string $address, string $sentence): RedirectResponse
    {
        $this->feedback->done($sentence);

        return $this->redirect->to($address);
    }

    /**
     * The status a page shown with a refusal is answered with: the one decider for every screen
     * (docs/design.md API-3). A rule's refusal, and a code a newer server sends that this frontend's
     * client does not know, are 422.
     *
     * @param  ShownRefusal  $refusal  The refusal.
     */
    public static function statusOf(ShownRefusal $refusal): int
    {
        return match ($refusal->knownCode()) {
            RefusalCode::Malformed => 400,
            RefusalCode::NoCredential => 401,
            RefusalCode::PermissionMissing, RefusalCode::ScopeExcludes, RefusalCode::SecondFactorNeeded, RefusalCode::ReauthenticationNeeded, RefusalCode::AddressBlocked => 403,
            RefusalCode::NotFound => 404,
            RefusalCode::OverLimit => 429,
            RefusalCode::Unavailable => 503,
            RefusalCode::Unexpected => 502,
            default => 422,
        };
    }
}
