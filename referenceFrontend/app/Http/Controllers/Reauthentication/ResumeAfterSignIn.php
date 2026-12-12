<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reauthentication;

use App\Http\Middleware\MarkCacheControl;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\ConfirmResponses;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\ConfirmOutcome;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `GET /confirm/again`: where a person comes back once they have signed in again because the server
 * said the browser was not signed in there to the session that asked for a reauthentication or the second factor
 * (`signInNeeded`, docs/design.md SEC-59, R91). A page kept across the sign-in, for this person only, is
 * opened again; a form asks anew for what it waited for and goes back to its page with the dialog
 * ({@see Reauthentications::afterSignIn()}). With nothing kept, the person is told nothing waits. A refusal to
 * ask anew is drawn in the face the form belongs to, and the form still waits; so it does where the API
 * cannot say who is signed in, which the page that says the member system cannot be reached tells.
 */
final readonly class ResumeAfterSignIn
{
    /**
     * @param  Reauthentications  $reauthentications  The form kept across the sign-in.
     * @param  ConfirmResponses  $responses  The page for an API that cannot say who is signed in.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private Reauthentications $reauthentications,
        private ConfirmResponses $responses,
        private Factory $views,
    ) {}

    /**
     * Carry on with the kept form.
     */
    public function __invoke(): Response|RedirectResponse
    {
        $face = $this->reauthentications->faceKeptAcrossSignIn();
        $next = $this->reauthentications->afterSignIn();
        if ($next instanceof RedirectResponse) {
            return $next;
        }
        if ($next instanceof ConfirmOutcome) {
            return $this->responses->to($next);
        }

        return new Response(
            $this->views->make('confirm.again', ['face' => $face, 'refusal' => $next])->render(),
            $next instanceof ShownRefusal ? AdminResponses::statusOf($next) : 404,
            MarkCacheControl::forFace($face),
        );
    }
}
