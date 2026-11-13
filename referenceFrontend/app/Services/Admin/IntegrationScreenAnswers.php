<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\ProofFor;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * How an admin screen answers what the API answered (docs/design.md API-3, SEC-59).
 *
 * A form's call is settled the one way: done, the browser goes back to the page with a sentence that
 * says so; refused, it goes back with the API's refusal in the API's own words and what the person typed
 * (never a secret); asked for a fresh proof, the person is sent to give it and comes back to send the
 * form again ({@see FreshProofs}). A
 * page that cannot be read is the refusal itself, with the status that fits, and a page whose operation
 * asks for a recent proof sends the person to give one and comes back to the page.
 */
final readonly class IntegrationScreenAnswers
{
    /**
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     * @param  AdminFeedback  $feedback  What the next page says.
     * @param  FreshProofs  $proofs  The fresh proof's round trip.
     * @param  UrlGenerator  $urls  The frontend's page that leads to the proof.
     * @param  Session  $session  Where what was typed is kept for the next page.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private RefusalsForPeople $refusals,
        private AdminFeedback $feedback,
        private FreshProofs $proofs,
        private UrlGenerator $urls,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * Settle a form's call.
     *
     * @param  object|true  $answer  What the operation answered: its success, or a Refusal.
     * @param  string  $operationId  The operation, for the log and the proof.
     * @param  string  $pageAddress  The page the form is on, where the browser goes back to.
     * @param  string  $doneSentence  What the page says once the change is made.
     * @param  ?ProofFor  $proof  The record and the form, where the operation asks for a fresh proof;
     *                            null where it never does.
     * @param  array<string, mixed>  $typed  What the person typed, to fill the
     *                                       form again after a refusal; never a secret.
     */
    public function settle(object|true $answer, string $operationId, string $pageAddress, string $doneSentence, ?ProofFor $proof = null, array $typed = []): RedirectResponse
    {
        if (! $answer instanceof Refusal) {
            $this->feedback->done($doneSentence);

            return new RedirectResponse($pageAddress, 303);
        }
        $shown = $this->refusals->forPerson($answer, $operationId);
        if ($proof !== null && $this->asksForProof($shown, $proof)) {
            $asked = $this->askProof($operationId, $proof);
            if ($asked instanceof RedirectResponse) {
                return $asked;
            }
            $shown = $asked;
        }

        return $this->back($shown, $pageAddress, $typed);
    }

    /**
     * Send the browser back to a form's page with a refusal.
     *
     * @param  ShownRefusal  $refusal  The refusal.
     * @param  string  $pageAddress  The page.
     * @param  array<string, mixed>  $typed  What the person typed, never a secret.
     */
    public function back(ShownRefusal $refusal, string $pageAddress, array $typed = []): RedirectResponse
    {
        $this->feedback->refused($refusal);
        $this->keepTyped($typed);

        return new RedirectResponse($pageAddress, 303);
    }

    /**
     * Keep what the person typed for the next page's form, as Laravel's old input. Never a secret.
     *
     * @param  array<string, mixed>  $typed  What was typed, by field.
     */
    public function keepTyped(array $typed): void
    {
        if ($typed !== []) {
            $this->session->flash('_old_input', $typed);
        }
    }

    /**
     * Answer a page whose reading the API refused: the refusal itself, or, where the operation asks for
     * a recent proof, the person sent to give one and back to this page.
     *
     * @param  Refusal  $answer  The refusal.
     * @param  string  $operationId  The operation that read the page.
     * @param  string  $title  The page's title.
     * @param  ?ProofFor  $proof  The record and this page's request, where the operation asks for a proof.
     */
    public function unreadable(Refusal $answer, string $operationId, string $title, ?ProofFor $proof = null): Response|RedirectResponse
    {
        $shown = $this->refusals->forPerson($answer, $operationId);
        if ($proof !== null && $this->asksForProof($shown, $proof)) {
            $asked = $this->askProof($operationId, $proof);
            if ($asked instanceof RedirectResponse) {
                return $asked;
            }
            $shown = $asked;
        }

        return new Response($this->views->make('admin.refused', ['title' => $title, 'refusal' => $shown])->render(), self::statusOf($shown));
    }

    /**
     * The status a page that could not be read answers with, from the refusal's code.
     *
     * @param  ShownRefusal  $refusal  The refusal.
     */
    public static function statusOf(ShownRefusal $refusal): int
    {
        return match ($refusal->knownCode()) {
            RefusalCode::NotFound => 404,
            RefusalCode::PermissionMissing, RefusalCode::ScopeExcludes, RefusalCode::SecondFactorNeeded, RefusalCode::FreshProofNeeded => 403,
            RefusalCode::OverLimit => 429,
            RefusalCode::Unavailable => 503,
            RefusalCode::Unexpected => 502,
            default => 400,
        };
    }

    /**
     * Whether a refusal is the API asking for a fresh proof that the person can be sent to give: not
     * for a form already sent again after one, which is refused, never sent round again.
     *
     * @param  ShownRefusal  $refusal  The refusal.
     * @param  ProofFor  $proof  The record and the request.
     */
    private function asksForProof(ShownRefusal $refusal, ProofFor $proof): bool
    {
        return $refusal->knownCode() === RefusalCode::FreshProofNeeded && ! FreshProofs::wasResumed($proof->request);
    }

    /**
     * Ask for a proof for the request, and send the browser to the page that leads to it.
     *
     * @param  string  $operationId  The operation that asked for it.
     * @param  ProofFor  $proof  The record and the request.
     * @return RedirectResponse|ShownRefusal To the proof page, or the API's refusal to ask for one.
     */
    private function askProof(string $operationId, ProofFor $proof): RedirectResponse|ShownRefusal
    {
        $state = $this->proofs->ask($operationId, $proof->pathParameters, $proof->request);
        if (! is_string($state)) {
            return $this->refusals->forPerson($state, 'requestFreshProof');
        }

        return new RedirectResponse($this->urls->route('freshProof.show', ['state' => $state]), 303);
    }
}
