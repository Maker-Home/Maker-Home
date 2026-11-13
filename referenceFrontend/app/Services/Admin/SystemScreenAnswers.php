<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\RefusalCode;
use App\Contracts\ProvenAction;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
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
 * proof is needed, through the frontend's one round trip for a proof ({@see FreshProofs}), which offers
 * the same form to send again once the proof is given, so the same call is made once more with the same
 * data; a call the API still asks a proof for then is refused, never sent round again. A page whose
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
     * @param  FreshProofs  $proofs  Asks for a proof.
     * @param  RefusalsForPeople  $refusals  A refused request for a proof as the page shows it.
     * @param  UrlGenerator  $urls  The frontend's page that leads to the proof.
     * @param  Store  $session  Carries the sentence or the refusal, and what was typed, to the next page.
     */
    public function __construct(
        private FreshProofs $proofs,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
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
        if ($outcome instanceof ShownRefusal && $outcome->code === RefusalCode::FreshProofNeeded->value && ! FreshProofs::wasResumed($request)) {
            $proofPage = $this->askProof($operationId, $pathParameters, $request);
            if ($proofPage instanceof RedirectResponse) {
                return $proofPage;
            }
            $outcome = $proofPage;
        }

        return $this->answer($outcome, $input, $backTo, $doneTo);
    }

    /**
     * Ask for the proof a page's reading needs, so that the page is opened again once it is given.
     *
     * @param  string  $operationId  The operation the page reads with.
     * @param  array<string, string>  $pathParameters  That operation's path parameters, by name.
     * @param  Request  $request  The page's request, with its query.
     * @return RedirectResponse|ShownRefusal To the proof page, or the API's refusal to ask for one.
     */
    public function proofForPage(string $operationId, array $pathParameters, Request $request): RedirectResponse|ShownRefusal
    {
        return $this->askProof($operationId, $pathParameters, $request);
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
     * The status a page answers with when it shows a refusal in place of what it reads.
     *
     * @param  ShownRefusal  $refusal  The refusal.
     */
    public static function status(ShownRefusal $refusal): int
    {
        return match ($refusal->knownCode()) {
            RefusalCode::NoCredential => 401,
            RefusalCode::PermissionMissing, RefusalCode::ScopeExcludes, RefusalCode::SecondFactorNeeded, RefusalCode::FreshProofNeeded, RefusalCode::AddressBlocked => 403,
            RefusalCode::NotFound => 404,
            RefusalCode::OverLimit => 429,
            RefusalCode::Unavailable => 503,
            RefusalCode::Unexpected => 502,
            RefusalCode::Malformed => 400,
            default => 422,
        };
    }

    /**
     * Ask for a proof for the request, and send the browser to the page that leads to it.
     *
     * @param  string  $operationId  The operation that asked for it.
     * @param  array<string, string>  $pathParameters  Its path parameters, by name.
     * @param  Request  $request  The form or the page.
     * @return RedirectResponse|ShownRefusal To the proof page, or the API's refusal to ask for one.
     */
    private function askProof(string $operationId, array $pathParameters, Request $request): RedirectResponse|ShownRefusal
    {
        $state = $this->proofs->ask($operationId, $pathParameters, $request);
        if (! is_string($state)) {
            return $this->refusals->forPerson($state, 'requestFreshProof');
        }

        return new RedirectResponse($this->urls->route('freshProof.show', ['state' => $state]), 303);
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
