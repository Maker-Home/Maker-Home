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
 * `GET /confirm/again`: where a person comes back once they have signed in again because the server
 * said the browser was not signed in there to the session that asked for a proof or the second factor
 * (`signInNeeded`, docs/design.md SEC-59, R91). A page kept across the sign-in, for this person only, is
 * opened again; a form asks anew for what it waited for and goes back to its page with the dialog
 * ({@see FreshProofs::afterSignIn()}). With nothing kept, the person is told nothing waits. A refusal to
 * ask anew is drawn in the face the form belongs to.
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

        return new Response(
            $this->views->make('confirm.again', ['face' => $face, 'refusal' => $next])->render(),
            $next instanceof ShownRefusal ? AdminAnswers::statusOf($next) : 404,
        );
    }
}
