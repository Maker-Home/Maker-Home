<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Support\Admin\ConfirmOutcome;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * What the browser is answered when the dialog's answer was not given (docs/design.md SEC-59, R91): a
 * page that says it was already sent, that nothing waits, or that the member system cannot be reached
 * now; or, where the server says the browser must sign in again, the frontend's sign-in ended and the
 * person sent to sign in, the form kept for them across it ({@see Reauthentications::signInAgain()})
 * and asked again at `/confirm/again`.
 */
final readonly class ConfirmResponses
{
    /**
     * @param  Factory  $views  Blade.
     * @param  Reauthentications  $reauthentications  The form kept across a new sign-in, and the sign-in ended.
     */
    public function __construct(
        private Factory $views,
        private Reauthentications $reauthentications,
    ) {}

    /**
     * The answer for an outcome.
     *
     * @param  ConfirmOutcome  $outcome  Why nothing was given.
     */
    public function to(ConfirmOutcome $outcome): Response|RedirectResponse
    {
        return match ($outcome) {
            ConfirmOutcome::AlreadySent => new Response($this->views->make('confirm.sent')->render(), 409),
            ConfirmOutcome::NothingWaits => new Response($this->views->make('confirm.nothing')->render(), 404),
            ConfirmOutcome::Unreachable => new Response($this->views->make('confirm.unreachable')->render(), 503),
            ConfirmOutcome::SignInAgain => $this->reauthentications->signInAgain(),
        };
    }
}
