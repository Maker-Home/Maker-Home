<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Support\Kit\Repeater;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Where an admin form's browser goes once the API has answered (docs/design.md API-3, SEC-59): back to
 * a page, with the sentence for what was done, or with the refusal in the API's own words beside the
 * form and what was entered put back. A refusal that says a reauthentication is needed, when the form names
 * the record the reauthentication is for, or that the second factor is needed again, sends the browser back to the
 * page with the dialog that confirms it is you instead, and its one answer sends the form again
 * ({@see Reauthentications::roundTrip()}). Every answer is a 303, so a reload never sends the form twice.
 */
final readonly class FormOutcome
{
    /**
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show, logging the developer's message.
     * @param  Reauthentications  $reauthentications  The dialog that confirms it is you.
     * @param  AdminFeedback  $feedback  Where the sentence or the refusal is kept for the page.
     */
    public function __construct(
        private RefusalsForPeople $refusals,
        private Reauthentications $reauthentications,
        private AdminFeedback $feedback,
    ) {}

    /**
     * The action was done: back to a page that says so.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $to  The page's address.
     * @param  string  $done  What was done, for the person.
     */
    public function done(Request $request, string $to, string $done): RedirectResponse
    {
        $this->feedback->done($done);

        return new RedirectResponse($to, 303);
    }

    /**
     * A press of Add or Remove under a list of rows, sent with script off (App\Support\Kit\Repeater):
     * nothing is saved, and the browser goes back to the form, drawn with what was typed and one row more
     * or one row less. The form's controller asks this first.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $form  The form's name on its page.
     * @param  string  $backTo  The form's own page.
     * @return ?RedirectResponse Null where the form was sent by its Save, to be sent on.
     */
    public function rowsChanged(Request $request, string $form, string $backTo): ?RedirectResponse
    {
        $pressed = $request->input(Repeater::FIELD);
        // Read nothing more of a form that pressed no list's button: its files are the save's to take.
        if (! is_string($pressed)) {
            return null;
        }
        $input = Repeater::changed($request->except(['_token', Repeater::FIELD]), $pressed);
        if ($input === null) {
            return null;
        }
        $this->feedback->sentBack($form);
        $request->replace($input);
        $request->flash();

        return new RedirectResponse($backTo, 303);
    }

    /**
     * The API refused the action: back to the page with the refusal beside the form, or, for a
     * reauthentication the action needs or the second factor again, back to the page with the dialog. A form sent
     * after its dialog and still refused for the same reason is shown the refusal and never asked for
     * another (SEC-59).
     *
     * @param  Request  $request  The form's request.
     * @param  Refusal  $refusal  The API's refusal.
     * @param  string  $operation  The operation that refused, for the log.
     * @param  string  $form  The form's name on its page.
     * @param  string  $backTo  The page's address.
     * @param  ?array<string, string>  $reauthenticationFor  The record a reauthentication is for, as the operation's path
     *                                                       parameters by name; null for an action that never asks for one.
     */
    public function refused(Request $request, Refusal $refusal, string $operation, string $form, string $backTo, ?array $reauthenticationFor = null): RedirectResponse
    {
        $shown = $this->reauthentications->roundTrip($this->refusals->forPerson($refusal, $operation), $operation, $reauthenticationFor, $request);
        if ($shown instanceof RedirectResponse) {
            return $shown;
        }
        $this->feedback->refused($shown, $form);
        $request->flashExcept(['_token']);

        return new RedirectResponse($backTo, 303);
    }

    /**
     * The form arrived without the version of the record it was drawn from (App\Support\Admin\RecordTags::sent()
     * null), a fault of the page: nothing was sent, and it goes back to the page as the API's `ifMatchNeeded`
     * would, in its words, with what was entered put back, and the fault logged.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $operation  The operation the form would have called, for the log.
     * @param  string  $form  The form's name on its page.
     * @param  string  $backTo  The page's address.
     */
    public function untagged(Request $request, string $operation, string $form, string $backTo): RedirectResponse
    {
        $this->feedback->refused($this->refusals->untagged($operation), $form);
        $request->flashExcept(['_token']);

        return new RedirectResponse($backTo, 303);
    }
}
