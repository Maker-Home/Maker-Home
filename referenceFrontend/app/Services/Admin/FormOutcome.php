<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormFaults;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Where an admin form's browser goes once the API has answered (docs/design.md API-3, SEC-59): back to
 * a page, with the sentence for what was done, or with the refusal in the API's own words beside the
 * form and what was entered put back. A refusal that says a fresh proof is needed, when the form names
 * the record the proof is for, or that the second factor is needed again, sends the browser round the
 * sign-in pages instead, and the form is offered to send again once it is given ({@see FreshProofs::roundTrip()}). Every answer is a 303, so a reload never sends the form twice.
 */
final readonly class FormOutcome
{
    /**
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show, logging the developer's message.
     * @param  FreshProofs  $proofs  The round trip to the sign-in pages.
     */
    public function __construct(
        private RefusalsForPeople $refusals,
        private FreshProofs $proofs,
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
        $request->session()->flash(FormFaults::DONE_KEY, $done);

        return new RedirectResponse($to, 303);
    }

    /**
     * The API refused the action: back to the page with the refusal beside the form, or, for a fresh
     * proof the action needs or the second factor again, round the sign-in pages. A form sent again after
     * a round trip and still refused for the same reason is shown the refusal and never sent round for
     * another (SEC-59).
     *
     * @param  Request  $request  The form's request.
     * @param  Refusal  $refusal  The API's refusal.
     * @param  string  $operation  The operation that refused, for the log.
     * @param  string  $form  The form's name on its page.
     * @param  string  $backTo  The page's address.
     * @param  ?array<string, string>  $proofFor  The record a fresh proof is for, as the operation's path
     *                                            parameters by name; null for an action that never asks for one.
     */
    public function refused(Request $request, Refusal $refusal, string $operation, string $form, string $backTo, ?array $proofFor = null): RedirectResponse
    {
        $shown = $this->proofs->roundTrip($this->refusals->forPerson($refusal, $operation), $operation, $proofFor, $request);
        if ($shown instanceof RedirectResponse) {
            return $shown;
        }
        $request->session()->flash(FormFaults::REFUSAL_KEY, ['form' => $form, 'code' => $shown->code, 'message' => $shown->message, 'fields' => $shown->fields]);
        $request->flashExcept(['_token']);

        return new RedirectResponse($backTo, 303);
    }
}
