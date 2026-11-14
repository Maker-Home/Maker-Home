<?php

declare(strict_types=1);

namespace App\Http\Controllers\FreshProof;

use App\Services\Admin\AdminAnswers;
use App\Services\Admin\FreshProofs;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `GET /freshProof/again`: where a person comes back once they have signed in again because the server
 * said the browser was not signed in there to the session that asked for a proof or the second factor
 * (`error=signInNeeded`, docs/design.md SEC-59, R91). The form kept across the sign-in, for this person
 * only, asks anew for what it waited for ({@see FreshProofs::afterSignIn()}). With nothing kept, the
 * person is told nothing waits. A refusal to ask anew is drawn in the face the form belongs to.
 */
final readonly class ResumeAfterSignIn
{
    /**
     * @param  FreshProofs  $proofs  The form kept across the sign-in.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private FreshProofs $proofs,
        private Factory $views,
    ) {}

    /**
     * Carry on with the kept form.
     */
    public function __invoke(): Response|RedirectResponse
    {
        $face = $this->proofs->faceKeptAcrossSignIn();
        $next = $this->proofs->afterSignIn();
        if ($next instanceof RedirectResponse) {
            return $next;
        }
        if ($next instanceof ShownRefusal) {
            return new Response($this->views->make('freshProof.refused', ['face' => $face, 'refusal' => $next])->render(), AdminAnswers::statusOf($next));
        }

        return new Response($this->views->make('freshProof.nothing')->render(), 404);
    }
}
