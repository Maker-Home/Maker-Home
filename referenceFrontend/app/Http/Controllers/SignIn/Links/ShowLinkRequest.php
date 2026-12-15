<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\Links;

use App\Services\SignIn\SignInFlow;
use App\Support\Admin\FormFaults;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /signIn/linkRequest`: ask for a sign-in link (docs/design.md SEC-16, SEC-20), the sign-in page's
 * other way, a page of its own. One field, the address, and Send me a sign-in link; the answer is the same
 * whether or not the address is on file. `returnTo`, a path on the frontend, is kept as the page to go to
 * once signed in, as the sign-in page keeps it. A request that was refused comes back here, its refusal in
 * the server's words with the address typed put back ({@see AskForLink::SIGN_IN_FORM}).
 */
final readonly class ShowLinkRequest
{
    /**
     * @param  SignInFlow  $signIn  Where the page to go back to is kept.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private SignInFlow $signIn,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page to go back to in `returnTo`.
     */
    public function __invoke(Request $request): Response
    {
        $returnTo = $request->query('returnTo');
        if (is_string($returnTo)) {
            $this->signIn->keepReturnTo($returnTo);
        }
        $entered = $request->old('address');

        return new Response($this->views->make('signIn.links.linkRequest', [
            'refusal' => FormFaults::fromSession($request->session())->refusalFor(AskForLink::SIGN_IN_FORM),
            'address' => is_string($entered) ? $entered : '',
        ])->render());
    }
}
