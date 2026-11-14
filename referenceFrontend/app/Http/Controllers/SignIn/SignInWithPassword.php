<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\ApiClient\RefusalCode;
use App\Enums\SignInRefusal;
use App\Services\SignIn\SignInFlow;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /signIn/password`: pass the address and the password a person typed on to the server
 * (docs/design.md API-13, D199). It checks nothing and keeps nothing: the server decides. Signed in, the
 * browser goes to the page asked for, or to set up a second factor first; with a second factor to give,
 * to the step's page. Refused, the form is drawn again with the server's own words, the address put back
 * and the password field empty, and nothing flashed into the session. A refusal of this site's own (its
 * key may not pass sign-ins on, the server unavailable) is the plain page that says so.
 */
final readonly class SignInWithPassword
{
    /**
     * @param  SignInFlow  $signIn  The sign-in.
     * @param  UrlGenerator  $urls  The frontend's return address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private SignInFlow $signIn,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * Pass the form on.
     *
     * @param  Request  $request  The form, with `address` and `password`.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $address = $request->request->get('address');
        $address = is_string($address) ? $address : '';
        $password = $request->request->get('password');
        $next = $this->signIn->withPassword($address, is_string($password) ? $password : '', $this->urls->route('signIn.return'));
        if (is_string($next)) {
            return new RedirectResponse($next, 303);
        }
        if ($next instanceof ShownRefusal) {
            return new Response(
                $this->views->make('signIn.form', ['address' => $address, 'refusal' => $next])->render(),
                $next->knownCode() === RefusalCode::OverLimit ? 429 : 422,
            );
        }

        return self::refused($this->views, $next);
    }

    /**
     * The plain page for a sign-in that could not be finished here, with the status that fits.
     *
     * @param  Factory  $views  Blade.
     * @param  SignInRefusal  $refusal  Why.
     */
    public static function refused(Factory $views, SignInRefusal $refusal): Response
    {
        return new Response($views->make('signIn.refused', ['refusal' => $refusal])->render(), match ($refusal) {
            SignInRefusal::OverLimit => 429,
            SignInRefusal::Unavailable, SignInRefusal::KeyMayNotSignIn => 503,
            default => 400,
        });
    }
}
