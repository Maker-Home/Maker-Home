<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Where an admin form's browser goes once the API has answered (docs/design.md API-3, SEC-59): back to
 * a page, with the sentence for what was done, or with the refusal in the API's own words beside the
 * form and what was entered put back. A refusal that says a fresh proof is needed sends the browser to
 * give one instead, when the form names the record the proof is for, and the form is offered to send
 * again once it is given ({@see FreshProofs}). Every answer is a 303, so a reload never sends the form twice.
 */
final readonly class FormOutcome
{
    /**
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show, logging the developer's message.
     * @param  FreshProofs  $proofs  Asks for a fresh proof.
     * @param  UrlGenerator  $urls  The frontend's page that leads to the proof.
     */
    public function __construct(
        private RefusalsForPeople $refusals,
        private FreshProofs $proofs,
        private UrlGenerator $urls,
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
     * proof the action needs, on to give one.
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
        $session = $request->session();
        if ($proofFor !== null && $refusal->error->code === RefusalCode::FreshProofNeeded->value) {
            $state = $this->proofs->ask($operation, $proofFor, $request);
            if (is_string($state)) {
                return new RedirectResponse($this->urls->route('freshProof.show', ['state' => $state]), 303);
            }
            $refusal = $state;
            $operation = 'requestFreshProof';
        }
        $shown = $this->refusals->forPerson($refusal, $operation);
        $session->flash(FormFaults::REFUSAL_KEY, ['form' => $form, 'code' => $shown->code, 'message' => $shown->message, 'fields' => $shown->fields]);
        $request->flashExcept(['_token']);

        return new RedirectResponse($backTo, 303);
    }
}
