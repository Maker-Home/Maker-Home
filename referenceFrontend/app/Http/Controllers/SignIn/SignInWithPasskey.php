<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\ApiClient\RefusalCode;
use App\Enums\PageReason;
use App\Services\SignIn\SignInFlow;
use App\Services\SignIn\SignInFormPage;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /sign-in/passkey`: pass the browser's answer to the sign-in page's passkey challenge on to the
 * server (docs/design.md SEC-70, API-13, D199). It checks nothing and keeps nothing: the server decides.
 * Signed in, the passkey stands for both factors, so no second factor's step follows: the sign-in is
 * finished and the browser goes to the page asked for. Refused, the sign-in page is drawn again with the
 * server's own words above the passkey's button, and a new challenge. A refusal of this site's own (its
 * key may not pass sign-ins on, the server unavailable) is the plain page that says so.
 */
#[RespondsWith(PageReason::SignInSecret)]
final readonly class SignInWithPasskey
{
    /**
     * @param  SignInFlow  $signIn  The sign-in.
     * @param  SignInFormPage  $page  The sign-in page, drawn again after a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private SignInFlow $signIn,
        private SignInFormPage $page,
        private Factory $views,
    ) {}

    /**
     * Pass the answer on.
     *
     * @param  Request  $request  The form, with `answer`, the browser's public-key credential as JSON.
     *
     * @throws \JsonException When the passkey options cannot be written as JSON.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $answer = $request->request->get('answer');
        $next = $this->signIn->withPasskey(is_string($answer) ? $answer : '');
        if (is_string($next)) {
            return new RedirectResponse($next, 303);
        }
        if ($next instanceof ShownRefusal) {
            return $this->page->draw($request, '', null, $next, $next->knownCode() === RefusalCode::OverLimit ? 429 : 422);
        }

        return SignInWithPassword::refused($this->views, $next);
    }
}
