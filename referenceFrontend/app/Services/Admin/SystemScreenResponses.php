<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Contracts\ProvenAction;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * How an admin screen answers what a person sent, and how it carries on after a reauthentication
 * (docs/design.md SEC-59, API-3).
 *
 * A form is sent, the action (App\Contracts\ProvenAction) makes its call, and the browser is sent on: to
 * the page for what was done, with the sentence that says so; back to the form, with the API's refusal
 * and what the person typed, so each field at fault is marked; or, when the API answered that a
 * reauthentication or the second factor again is needed, through the one dialog that confirms it is you
 * ({@see Reauthentications::roundTrip()}), whose one answer sends the same form again, so the same call is
 * made once more with the same data; a call still refused so then is shown as refused, never asked
 * again. A page whose reading asks for a reauthentication is drawn under the dialog and opened again once it is
 * given. What the person typed into a secret field
 * is never put back into a form.
 *
 * Each answer goes through {@see FormOutcome}, the one path.
 */
final readonly class SystemScreenResponses
{
    /**
     * @param  Reauthentications  $reauthentications  The dialog that confirms it is you.
     * @param  FormOutcome  $outcome  Carries the sentence or the refusal, and what was typed, to the next page.
     */
    public function __construct(
        private Reauthentications $reauthentications,
        private FormOutcome $outcome,
    ) {}

    /**
     * Carry out an action the person sent.
     *
     * @param  ProvenAction  $action  The action.
     * @param  Request  $request  The form the person sent, which is offered again after a reauthentication.
     * @param  string  $operationId  The operation it calls, for the reauthentication, as the contract names it.
     * @param  array<string, string>  $pathParameters  That operation's path parameters, by name.
     * @param  array<string, mixed>  $data  The action's data.
     * @param  array<string, string>  $input  What the form is filled with again if the action is refused.
     * @param  string  $backTo  The form's page.
     * @param  string  $doneTo  The page to go to once it is done.
     */
    public function carryOut(ProvenAction $action, Request $request, string $operationId, array $pathParameters, array $data, array $input, string $backTo, string $doneTo): RedirectResponse
    {
        return $this->settle($action->perform($data), $request, $operationId, $pathParameters, $input, $backTo, $doneTo);
    }

    /**
     * Send the browser on with what came of a call the screen made itself, as {@see carryOut()} does with
     * what came of an action's: a screen whose call goes with the version tag its form sent
     * (App\Support\Admin\RecordTags) makes it where it reads the form, and the same form is sent again
     * after a reauthentication, so the same call is made once more.
     *
     * @param  string|ShownRefusal  $outcome  The sentence that says it was done, or the API's refusal as a person may see it.
     * @param  Request  $request  The form the person sent, which is offered again after a reauthentication.
     * @param  string  $operationId  The operation it called, for the reauthentication, as the contract names it.
     * @param  array<string, string>  $pathParameters  That operation's path parameters, by name.
     * @param  array<string, string>  $input  What the form is filled with again if the call was refused.
     * @param  string  $backTo  The form's page.
     * @param  string  $doneTo  The page to go to once it is done.
     */
    public function settle(string|ShownRefusal $outcome, Request $request, string $operationId, array $pathParameters, array $input, string $backTo, string $doneTo): RedirectResponse
    {
        if ($outcome instanceof ShownRefusal) {
            $outcome = $this->reauthentications->roundTrip($outcome, $operationId, $pathParameters, $request);
            if ($outcome instanceof RedirectResponse) {
                return $outcome;
            }
        }

        return $this->respond($outcome, $request, $input, $backTo, $doneTo);
    }

    /**
     * Ask for the reauthentication a page's reading needs, so that the page is opened again once it is given; a
     * page opened again after one and still refused is shown as refused.
     *
     * @param  ShownRefusal  $refusal  The API's refusal of the page's reading.
     * @param  string  $operationId  The operation the page reads with.
     * @param  array<string, string>  $pathParameters  That operation's path parameters, by name.
     * @param  Request  $request  The page's request, with its query.
     * @return RedirectResponse|ShownRefusal The refusal to show, which the page is drawn with under the dialog.
     */
    public function reauthenticationForPage(ShownRefusal $refusal, string $operationId, array $pathParameters, Request $request): RedirectResponse|ShownRefusal
    {
        return $this->reauthentications->roundTrip($refusal, $operationId, $pathParameters, $request);
    }

    /**
     * Send the browser back to the form with a refusal the screen made itself, before any call.
     *
     * @param  ShownRefusal  $refusal  The refusal.
     * @param  Request  $request  The form the person sent.
     * @param  array<string, string>  $input  What the form is filled with again.
     * @param  string  $backTo  The form's page.
     */
    public function refused(ShownRefusal $refusal, Request $request, array $input, string $backTo): RedirectResponse
    {
        return $this->outcome->refusedShown($request, $refusal, null, $backTo, $input);
    }

    /**
     * Send the browser on with what came of the action.
     *
     * @param  string|ShownRefusal  $outcome  The sentence that says it was done, or the refusal.
     * @param  Request  $request  The form the person sent.
     * @param  array<string, string>  $input  What the form is filled with again.
     * @param  string  $backTo  The form's page.
     * @param  string  $doneTo  The page for what was done.
     */
    private function respond(string|ShownRefusal $outcome, Request $request, array $input, string $backTo, string $doneTo): RedirectResponse
    {
        if (is_string($outcome)) {
            return $this->outcome->done($request, $doneTo, $outcome);
        }

        return $this->outcome->refusedShown($request, $outcome, null, $backTo, $input);
    }
}
