<?php

declare(strict_types=1);

namespace App\Http\Controllers\FreshProof;

use App\Services\Admin\FreshProofs;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /freshProof/return`: where the server's proof page sends the browser back, with the state the
 * proof was asked with (docs/design.md SEC-59). The form that waited under that state is offered once,
 * to send again now that the proof is given; the person presses to finish, so nothing is sent for them
 * unseen, and the form carries only the state ({@see FreshProofs::offer()}). A page that only reads is
 * opened again at once, with its query. The browser's session id is replaced here, as at each fresh
 * proof (SEC-19). A state nothing waits under, an old one or one from another browser, is answered as
 * not found.
 */
final readonly class FinishFreshProof
{
    /**
     * @param  FreshProofs  $proofs  The forms that wait.
     * @param  Session  $session  The browser's session, whose id is replaced.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private FreshProofs $proofs,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * Offer the waiting form.
     *
     * @param  Request  $request  The request, with the state in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $state = $request->query('state');
        $pending = is_string($state) && $state !== '' ? $this->proofs->offer($state) : null;
        if ($pending === null) {
            return new Response($this->views->make('freshProof.nothing')->render(), 404);
        }
        $this->session->regenerate();
        if ($pending->method === 'GET') {
            return new RedirectResponse($pending->input === [] ? $pending->path : $pending->path.'?'.http_build_query($pending->input), 303);
        }

        return new Response($this->views->make('freshProof.finish', ['pending' => $pending, 'state' => $state])->render());
    }
}
