<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Contracts\ProvenAction;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Store;

/**
 * How an admin screen answers what a person sent, and how it carries on after a fresh proof
 * (docs/design.md SEC-59, API-3).
 *
 * A form is sent, the action (App\Contracts\ProvenAction) makes its call, and the browser is sent on: to
 * the page for what was done, with the sentence that says so; back to the form, with the API's refusal
 * and what the person typed, so each field at fault is marked; or, when the API answered that a fresh
 * proof or the second factor again is needed, through the frontend's one round trip to the sign-in pages
 * ({@see FreshProofs::roundTrip()}), which offers the same form to send again once it is given, so the
 * same call is made once more with the same data; a call still refused so then is shown as refused,
 * never sent round again. A page whose
 * reading asks for a proof is opened again once it is given. What the person typed into a secret field
 * is never put back into a form.
 *
 * The sentence and the refusal travel to the next page in the session, flashed for that one request.
 */
final readonly class SystemScreenAnswers
{
    /** The session key of the sentence that says what was done. */
    public const string DONE = 'admin.done';

    /** The session key of the refusal to show. */
    public const string REFUSAL = 'admin.refusal';

    /**
     * @param  FreshProofs  $proofs  The round trip to the sign-in pages.
     * @param  Store  $session  Carries the sentence or the refusal, and what was typed, to the next page.
     */
    public function __construct(
        private FreshProofs $proofs,
        private Store $session,
    ) {}

    /**
     * Carry out an action the person sent.
     *
     * @param  ProvenAction  $action  The action.
     * @param  Request  $request  The form the person sent, which is offered again after a proof.
     * @param  string  $operationId  The operation it calls, for the proof, as the contract names it.
     * @param  array<string, string>  $pathParameters  That operation's path parameters, by name.
     * @param  array<string, mixed>  $data  The action's data.
     * @param  array<string, string>  $input  What the form is filled with again if the action is refused.
     * @param  string  $backTo  The form's page.
     * @param  string  $doneTo  The page to go to once it is done.
     */
    public function carryOut(ProvenAction $action, Request $request, string $operationId, array $pathParameters, array $data, array $input, string $backTo, string $doneTo): RedirectResponse
    {
        $outcome = $action->perform($data);
        if ($outcome instanceof ShownRefusal) {
            $outcome = $this->proofs->roundTrip($outcome, $operationId, $pathParameters, $request);
            if ($outcome instanceof RedirectResponse) {
                return $outcome;
            }
        }

        return $this->answer($outcome, $input, $backTo, $doneTo);
    }

    /**
     * Ask for the proof a page's reading needs, so that the page is opened again once it is given; a
     * page opened again after one and still refused is shown as refused.
     *
     * @param  ShownRefusal  $refusal  The API's refusal of the page's reading.
     * @param  string  $operationId  The operation the page reads with.
     * @param  array<string, string>  $pathParameters  That operation's path parameters, by name.
     * @param  Request  $request  The page's request, with its query.
     * @return RedirectResponse|ShownRefusal Round the sign-in pages, or the refusal to show.
     */
    public function proofForPage(ShownRefusal $refusal, string $operationId, array $pathParameters, Request $request): RedirectResponse|ShownRefusal
    {
        return $this->proofs->roundTrip($refusal, $operationId, $pathParameters, $request);
    }

    /**
     * The sentence the page before left, saying what was done.
     */
    public function done(): ?string
    {
        $done = $this->session->get(self::DONE);

        return is_string($done) ? $done : null;
    }

    /**
     * The refusal the page before left.
     */
    public function refusal(): ?ShownRefusal
    {
        $stored = $this->session->get(self::REFUSAL);
        if (! is_array($stored) || ! is_string($stored['code'] ?? null) || ! is_string($stored['message'] ?? null) || ! is_array($stored['fields'] ?? null)) {
            return null;
        }
        $fields = [];
        foreach ($stored['fields'] as $field => $message) {
            if (is_string($message)) {
                $fields[(string) $field] = $message;
            }
        }

        return new ShownRefusal($stored['code'], $stored['message'], $fields);
    }

    /**
     * Send the browser on with what came of the action.
     *
     * @param  string|ShownRefusal  $outcome  The sentence that says it was done, or the refusal.
     * @param  array<string, string>  $input  What the form is filled with again.
     * @param  string  $backTo  The form's page.
     * @param  string  $doneTo  The page for what was done.
     */
    private function answer(string|ShownRefusal $outcome, array $input, string $backTo, string $doneTo): RedirectResponse
    {
        if (is_string($outcome)) {
            $this->session->flash(self::DONE, $outcome);

            return new RedirectResponse($doneTo);
        }
        $this->session->flash(self::REFUSAL, ['code' => $outcome->code, 'message' => $outcome->message, 'fields' => $outcome->fields]);
        $this->session->flashInput($input);

        return new RedirectResponse($backTo);
    }
}
